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
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Ast\Elimination\EliminationSafetyPolicy;
use TypePHP\Internal\Ast\Elimination\Evaluator\GeneratorEvaluator;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Checker\ConditionalChecker;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockNormalizer;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\GenericTypeAlias;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\StubManager;

/**
 * @internal Injects parameter checks, return checks, param-out checks, and generator interceptors into functions and methods.
 */
final class FunctionContractInjector
{
    private const ITERABLE_TYPES = [
        'iterable' => true,
        'traversable' => true,
        'generator' => true,
        'iterator' => true,
        'iteratoraggregate' => true,
    ];

    private const CALLABLE_TYPES = [
        'callable' => true,
        'closure' => true,
    ];

    /**
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool, isTrait?: bool, aliases?: array<string, TypeNode|GenericTypeAlias>, templates?: array<string, TemplateTagValueNode>}|null $classContext
     */
    public static function inject(
        Node\Stmt\Function_|Node\Stmt\ClassMethod $node,
        ?array $classContext = null,
        string $currentFile = '',
        ?string $currentNamespace = null
    ): void {
        if ($node->stmts === null) {
            return;
        }

        $isClassMethod = $node instanceof Node\Stmt\ClassMethod;
        $doc = self::resolveDocComment($node, $classContext);
        $docText = $doc !== null ? $doc->getText() : '';

        $hasInheritance = $classContext['hasInheritance'] ?? true;
        $hasRealInheritance = $isClassMethod ? ($classContext['hasRealInheritance'] ?? $hasInheritance) : false;
        $hasPropertyWithDoc = $classContext['hasPropertyWithDoc'] ?? true;
        $isReadonlyClass = $classContext['isReadonly'] ?? false;
        $isFinalClass = $classContext['isFinal'] ?? false;
        $hasClassTemplates = $classContext['hasTemplates'] ?? false;

        $methodName = $isClassMethod ? strtolower($node->name->toString()) : '';
        $isConstructor = $isClassMethod && $methodName === '__construct';

        if ($isConstructor && ! $hasPropertyWithDoc) {
            foreach ($node->params as $param) {
                if ($param->isPromoted() && $param->getDocComment() !== null) {
                    $hasPropertyWithDoc = true;

                    break;
                }
            }
        }

        $isMagicLifecycle = $isClassMethod && \in_array($methodName, ['__construct', '__destruct', '__clone'], true);
        $isMagicGet = $isClassMethod && $methodName === '__get';
        $isMagicCall = $isClassMethod && ($methodName === '__call' || $methodName === '__callstatic');
        $isNativeNever = $node->returnType instanceof Node\Identifier && strtolower($node->returnType->name) === 'never';
        $isNativeVoid = $node->returnType instanceof Node\Identifier && strtolower($node->returnType->name) === 'void';
        $isPrivate = $isClassMethod && $node->isPrivate();

        $paramCount = \count($node->params);

        $phpDocNode = null;
        $returnTypeNode = null;
        $hasMethodTemplates = false;
        $declaredTemplates = [];
        $paramTags = [];
        $paramOutTags = [];
        $selfOutType = null;

        if ($doc !== null) {
            try {
                $phpDocNode = DocblockExtractor::parseDocString($doc->getText());
                $returnTag = DocblockExtractor::getReturnTag($phpDocNode);
                if ($returnTag !== null) {
                    $returnTypeNode = $returnTag->type;
                }
                $declaredTemplates = DocblockExtractor::extractTemplates($phpDocNode);
                $hasMethodTemplates = $declaredTemplates !== [];
                $paramTags = DocblockExtractor::getParamTags($phpDocNode);
                $paramOutTags = DocblockExtractor::getParamOutTags($phpDocNode);
                $selfOutType = DocblockExtractor::getSelfOutTag($phpDocNode);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        $effectiveAliases = $classContext['aliases'] ?? [];
        if ($phpDocNode !== null && (str_contains($docText, '-type') || str_contains($docText, 'import-type'))) {
            $effectiveAliases = self::mergeDocblockAliases($phpDocNode, $effectiveAliases, $currentFile, $currentNamespace);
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

        $hasReturnDoc = $returnTypeNode !== null;

        $hasReturn = ! $isMagicLifecycle
            && ! $isNativeNever
            && ! ($isNativeVoid && ! $hasReturnDoc)
            && ($isMagicGet || $isMagicCall || self::hasReturnContracts(
                $returnTypeNode,
                $isClassMethod,
                $hasInheritance,
                $isPrivate,
                $classContext === null,
            ));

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
                || $hasInheritance
                || (isset($resolvedParamTypes[$pName]) && ! self::isUnconstrainedDocType($resolvedParamTypes[$pName]))
                || (isset($resolvedParamTypes['']) && ! self::isUnconstrainedDocType($resolvedParamTypes['']))
            ) {
                $checkedByRefParams[] = $pName;
            }
        }

        $hasParamOut = $checkedByRefParams !== [];

        $hasSelfOutDoc = $selfOutType !== null;
        $hasSelfOut = $isClassMethod && ! $node->isStatic() && ($hasSelfOutDoc || ($hasClassTemplates && $hasRealInheritance));

        $hasBoundedClassTemplateDefault = false;
        if ($isConstructor && $hasClassTemplates) {
            foreach ($classContext['templates'] ?? [] as $tTag) {
                if ($tTag->bound !== null && $tTag->default !== null) {
                    $hasBoundedClassTemplateDefault = true;

                    break;
                }
            }
        }

        $isDirectUnitTest = ($classContext === null);
        $hasParam = ($isMagicGet || $isMagicCall)
            || ($isDirectUnitTest && $isClassMethod)
            || $hasMethodTemplates
            || ($isClassMethod && $node->isStatic() && $hasClassTemplates)
            || $hasBoundedClassTemplateDefault
            || ($paramCount > 0 && (
                $hasParamOutDoc
                || ($returnTypeNode !== null && ConditionalChecker::containsConditional($returnTypeNode))
                || ($selfOutType !== null && ConditionalChecker::containsConditional($selfOutType))
                || ($isClassMethod && $hasInheritance && ! $isPrivate)
                || $node->attrGroups !== []
                || self::hasParamDocContracts($resolvedParamTypes)
                || ($isConstructor && $hasPropertyWithDoc)
            ));

        if (! $hasParam && ! $hasReturn && ! $hasParamOut && ! $hasSelfOut) {
            return;
        }

        $thisArg = self::resolveThisArg($isClassMethod, $node);

        $needsReturnVars = ($hasParam && $paramCount > 0 && (
            ($isClassMethod && $hasInheritance)
            || ($returnTypeNode !== null && ConditionalChecker::containsConditional($returnTypeNode))
            || ($selfOutType !== null && ConditionalChecker::containsConditional($selfOutType))
            || $hasParamOut
            || ($isClassMethod && ($isMagicGet || $isMagicCall))
        ));

        $useDynamicMethodKey = $isClassMethod && ! $isPrivate && ! $isFinalClass;
        $isTrait = $classContext['isTrait'] ?? false;

        /** @var ?list<string> $lazySelfOutParamNames */
        $lazySelfOutParamNames = null;
        if (
            $needsReturnVars
            && $isConstructor
            && $isFinalClass
            && ! $isTrait
            && ! $hasMethodTemplates
            && $hasClassTemplates
            && ! $hasReturn
            && ! $hasParamOut
            && ! $hasSelfOutDoc
            && $paramCount === 2
            && ! $node->params[0]->variadic
            && ! $node->params[1]->variadic
            && ! $node->params[0]->byRef
            && ! $node->params[1]->byRef
            && $node->params[0]->var instanceof Node\Expr\Variable
            && \is_string($node->params[0]->var->name)
            && $node->params[1]->var instanceof Node\Expr\Variable
            && \is_string($node->params[1]->var->name)
        ) {
            $p0Name = $node->params[0]->var->name;
            $p1Name = $node->params[1]->var->name;
            $unmutated = self::findUnmutatedVariables($node->stmts ?? [], [$p0Name => true, $p1Name => true]);
            if (isset($unmutated[$p0Name], $unmutated[$p1Name])) {
                $needsReturnVars = false;
                $lazySelfOutParamNames = [$p0Name, $p1Name];
            }
        }

        if (
            $hasParam
            && ! $isConstructor
            && ! $isMagicGet
            && ! $isMagicCall
            && ! $hasMethodTemplates
            && ! $hasParamOut
            && ! $hasSelfOut
            && ! $isTrait
            && ! ($isClassMethod && $node->isStatic() && $hasClassTemplates)
            && self::canEliminateSetupScope(
                $node,
                $phpDocNode,
                $isClassMethod,
                $isPrivate,
                $hasRealInheritance,
                $returnTypeNode,
                $hasReturn,
                $resolvedParamTypes,
                $effectiveTemplates,
                $currentFile,
                $currentNamespace
            )
        ) {
            $hasParam = false;
            $needsReturnVars = false;
        }

        if (! $hasParam && ! $hasReturn && ! $hasParamOut && ! $hasSelfOut) {
            return;
        }

        $injectedStmts = [];
        if ($hasParam) {
            $useFastCtor2 = $isFinalClass && $isConstructor && ! $isTrait && ! $hasMethodTemplates && $hasClassTemplates;
            $injectedStmts = self::buildParamInjections(
                $node->params,
                $thisArg,
                $isReadonlyClass,
                $needsReturnVars,
                $useDynamicMethodKey,
                $resolvedParamTypes,
                $effectiveTemplates,
                $isTrait,
                $node->stmts ?? [],
                $useFastCtor2
            );
        }

        $trustedParamTypes = self::collectTrustedParamTypes($node, $effectiveTemplates, $resolvedParamTypes, $currentFile, $currentNamespace);

        if ($hasReturn || $hasParamOut || $hasSelfOut) {
            $node->stmts = self::isGenerator($node)
                ? self::wrapGeneratorReturns(
                    $node->stmts,
                    $thisArg,
                    $node,
                    $classContext,
                    $returnTypeNode,
                    $currentFile,
                    $hasMethodTemplates,
                    $needsReturnVars,
                    $checkedByRefParams,
                    $hasSelfOut,
                    $hasParam,
                    $trustedParamTypes,
                    $useDynamicMethodKey,
                    $currentNamespace,
                    $effectiveAliases,
                    $isTrait
                )
                : self::wrapNonGeneratorReturns(
                    $node->stmts,
                    $thisArg,
                    $isNativeVoid,
                    $needsReturnVars,
                    $hasReturn,
                    $checkedByRefParams,
                    $hasSelfOut,
                    $node->byRef,
                    $node,
                    $classContext,
                    $returnTypeNode,
                    $currentFile,
                    $trustedParamTypes,
                    $useDynamicMethodKey,
                    ! $isMagicGet && ! $isMagicCall,
                    $currentNamespace,
                    $effectiveAliases,
                    $isMagicGet,
                    $isTrait,
                    $lazySelfOutParamNames
                );
        }

        $node->stmts = [...$injectedStmts, ...$node->stmts];
    }

    /**
     * @param array<string, TypeNode> $resolvedParamTypes
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     */
    public static function canEliminateSetupScope(
        Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\Expr\Closure|Node\Expr\ArrowFunction $node,
        ?PhpDocNode $phpDocNode,
        bool $isClassMethod,
        bool $isPrivate,
        bool $hasRealInheritance,
        ?TypeNode $returnTypeNode,
        bool $hasReturn,
        array $resolvedParamTypes = [],
        array $effectiveTemplates = [],
        string $currentFile = '',
        ?string $currentNamespace = null
    ): bool {
        if (! Config::isEliminateStaticallyProvenChecksEnabled()) {
            return false;
        }

        if ($node->attrGroups !== []) {
            return false;
        }

        if ($isClassMethod && ! $isPrivate && $hasRealInheritance) {
            return false;
        }

        if ($hasReturn && ($returnTypeNode !== null && ConditionalChecker::containsConditional($returnTypeNode))) {
            return false;
        }

        $paramTags = $phpDocNode !== null ? DocblockExtractor::getParamTags($phpDocNode) : [];
        if (isset($paramTags[''])) {
            return false;
        }

        $strictNullability = ! Config::isRespectNativeNullabilityEnabled();

        foreach ($node->params as $param) {
            if ($param->variadic || ! ($param->var instanceof Node\Expr\Variable) || ! \is_string($param->var->name)) {
                return false;
            }

            $pName = $param->var->name;
            $pTypeNode = $resolvedParamTypes[$pName] ?? null;

            if (self::isCallableCandidate($param, $pTypeNode, $effectiveTemplates) || self::isIterableCandidate($param, $pTypeNode, $effectiveTemplates)) {
                return false;
            }

            $paramTag = $paramTags[$pName] ?? null;

            if ($paramTag === null) {
                if ($hasRealInheritance) {
                    return false;
                }

                continue;
            }

            $docType = $pTypeNode ?? $paramTag->type;

            if ($strictNullability && self::hasNullDefault($param) && ! self::docTypeAllowsNull($docType)) {
                return false;
            }

            if (! self::nativeParamSatisfiesDocType($param->type, $docType, $effectiveTemplates, $currentFile, $currentNamespace)) {
                return false;
            }
        }

        return true;
    }

    private static function hasNullDefault(Node\Param $param): bool
    {
        return $param->default instanceof Node\Expr\ConstFetch
            && strtolower($param->default->name->toString()) === 'null';
    }

    private static function docTypeAllowsNull(TypeNode $type): bool
    {
        if ($type instanceof NullableTypeNode) {
            return true;
        }

        if ($type instanceof IdentifierTypeNode) {
            $lower = strtolower($type->name);

            return $lower === 'null' || $lower === 'mixed';
        }

        if ($type instanceof \PHPStan\PhpDocParser\Ast\Type\ConstTypeNode) {
            return $type->constExpr instanceof \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode;
        }

        if ($type instanceof UnionTypeNode) {
            foreach ($type->types as $member) {
                if (self::docTypeAllowsNull($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     */
    private static function nativeParamSatisfiesDocType(
        Node\Identifier|Node\Name|Node\ComplexType|null $nativeType,
        TypeNode $docType,
        array $effectiveTemplates = [],
        string $currentFile = '',
        ?string $currentNamespace = null
    ): bool {
        if ($docType instanceof IdentifierTypeNode && strtolower($docType->name) === 'mixed') {
            return true;
        }

        if ($nativeType === null) {
            return false;
        }

        if ($nativeType instanceof Node\Identifier && strtolower($nativeType->name) === 'null') {
            return self::docTypeAllowsNull($docType);
        }

        if ($nativeType instanceof Node\NullableType) {
            if ($docType instanceof NullableTypeNode) {
                return self::nativeParamSatisfiesDocType($nativeType->type, $docType->type, $effectiveTemplates, $currentFile, $currentNamespace);
            }

            if ($docType instanceof UnionTypeNode) {
                $hasNull = false;
                foreach ($docType->types as $member) {
                    if ($member instanceof IdentifierTypeNode && strtolower($member->name) === 'null') {
                        $hasNull = true;

                        break;
                    }
                }

                return $hasNull && self::nativeParamSatisfiesDocType($nativeType->type, $docType, $effectiveTemplates, $currentFile, $currentNamespace);
            }

            return false;
        }

        if ($nativeType instanceof Node\UnionType) {
            foreach ($nativeType->types as $t) {
                if (! self::nativeParamSatisfiesDocType($t, $docType, $effectiveTemplates, $currentFile, $currentNamespace)) {
                    return false;
                }
            }

            return true;
        }

        if ($docType instanceof NullableTypeNode) {
            return self::nativeParamSatisfiesDocType($nativeType, $docType->type, $effectiveTemplates, $currentFile, $currentNamespace);
        }

        if ($docType instanceof UnionTypeNode) {
            foreach ($docType->types as $member) {
                if (self::nativeParamSatisfiesDocType($nativeType, $member, $effectiveTemplates, $currentFile, $currentNamespace)) {
                    return true;
                }
            }

            return false;
        }

        if ($nativeType instanceof Node\Name && $docType instanceof IdentifierTypeNode) {
            if (
                isset($effectiveTemplates[$docType->name])
                || $docType->getAttribute('typephp_recursive_alias') !== null
            ) {
                return false;
            }

            $lowerDoc = strtolower($docType->name);
            if ($lowerDoc === 'object') {
                return true;
            }

            if (
                ! $nativeType->isFullyQualified()
                && ! $nativeType->isRelative()
                && strtolower($nativeType->toString()) === 'self'
                && $lowerDoc === 'self'
            ) {
                return true;
            }

            return StaticTypeEvaluator::classNamesMatch($nativeType, $docType->name, $currentFile, $currentNamespace);
        }

        if ($nativeType instanceof Node\Identifier && $docType instanceof IdentifierTypeNode) {
            $native = strtolower($nativeType->name);
            $doc = strtolower($docType->name);

            if ($native === $doc) {
                return true;
            }

            return match ($native) {
                'int' => \in_array($doc, ['integer', 'float', 'double', 'array-key', 'scalar', 'numeric', 'number'], true),
                'string' => \in_array($doc, ['array-key', 'scalar'], true),
                'bool' => \in_array($doc, ['boolean', 'scalar'], true),
                'float' => \in_array($doc, ['double', 'scalar', 'numeric', 'number'], true),
                'array' => $doc === 'iterable',
                default => false,
            };
        }

        return false;
    }

    /**
     * Extracts concrete parameter contracts and verifies they are never mutated in the body.
     *
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     * @param array<string, TypeNode> $resolvedParamTypes
     *
     * @return array<string, TypeNode>
     */
    private static function collectTrustedParamTypes(
        Node\Stmt\Function_|Node\Stmt\ClassMethod $node,
        array $effectiveTemplates,
        array $resolvedParamTypes,
        string $currentFile,
        ?string $currentNamespace = null
    ): array {
        if ($node->stmts === null || $node->stmts === [] || $node->params === []) {
            return [];
        }

        if (
            ! Config::isEliminateStaticallyProvenChecksEnabled()
            || Config::getOnViolation() !== 'throw'
            || ! Config::isParamsEnabled()
        ) {
            return [];
        }

        $candidateNames = [];
        foreach ($node->params as $p) {
            if (! $p->byRef && ! $p->variadic && $p->var instanceof Node\Expr\Variable && \is_string($p->var->name)) {
                $candidateNames[$p->var->name] = true;
            }
        }

        if ($candidateNames === []) {
            return [];
        }

        $unmutatedNames = self::findUnmutatedVariables($node->stmts, $candidateNames);
        if ($unmutatedNames === []) {
            return [];
        }

        $trustedTypes = [];
        foreach ($node->params as $p) {
            if ($p->variadic || ! ($p->var instanceof Node\Expr\Variable) || ! \is_string($p->var->name)) {
                continue;
            }

            $pName = $p->var->name;
            if (! isset($unmutatedNames[$pName])) {
                continue;
            }

            $allowsNullNatively = self::parameterAllowsNullNatively($p);
            if ($allowsNullNatively && (Config::isRespectNativeNullabilityEnabled() || ! isset($resolvedParamTypes[$pName]))) {
                continue;
            }

            $typeNode = null;
            if (isset($resolvedParamTypes[$pName])) {
                $typeNode = $resolvedParamTypes[$pName];
            } elseif ($p->type !== null) {
                if ($p->type instanceof Node\Identifier) {
                    $typeNode = new IdentifierTypeNode($p->type->name);
                } elseif ($p->type instanceof Node\NullableType && $p->type->type instanceof Node\Identifier) {
                    $typeNode = new NullableTypeNode(new IdentifierTypeNode($p->type->type->name));
                }
            }

            if ($typeNode === null) {
                continue;
            }

            if ($effectiveTemplates !== [] && DocblockParser::typeReferencesTemplate($typeNode, $effectiveTemplates)) {
                continue;
            }

            if ($currentFile !== '') {
                $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $currentFile, $currentNamespace, false);
            }

            if ($effectiveTemplates !== [] && DocblockParser::typeReferencesTemplate($typeNode, $effectiveTemplates)) {
                continue;
            }

            if ($typeNode instanceof IdentifierTypeNode && strtolower($typeNode->name) === 'mixed') {
                continue;
            }

            if (self::containsObjectShape($typeNode)) {
                continue;
            }

            $trustedTypes[$pName] = $typeNode;
        }

        return $trustedTypes;
    }

    /**
     * Checks whether a TypeNode contains any ObjectShapeNode whose property contracts
     * can be mutated in-place through copied object handles or by-value loops.
     *
     * @param array<int, true> $visited
     */
    private static function containsObjectShape(TypeNode $typeNode, array $visited = []): bool
    {
        while ($typeNode instanceof NullableTypeNode || $typeNode instanceof ArrayTypeNode) {
            $typeNode = $typeNode->type;
        }

        if ($typeNode instanceof ObjectShapeNode) {
            return true;
        }

        if ($typeNode instanceof TemplateDeclarationTypeNode) {
            return self::containsObjectShape($typeNode->bound, $visited);
        }

        if ($typeNode instanceof IdentifierTypeNode) {
            $recursiveTarget = $typeNode->getAttribute('typephp_recursive_alias');
            if ($recursiveTarget instanceof TypeNode) {
                $id = spl_object_id($recursiveTarget);
                if (! isset($visited[$id])) {
                    $visited[$id] = true;

                    return self::containsObjectShape($recursiveTarget, $visited);
                }
            }

            return false;
        }

        if ($typeNode instanceof GenericTypeNode) {
            if (self::containsObjectShape($typeNode->type, $visited)) {
                return true;
            }

            foreach ($typeNode->genericTypes as $genericArg) {
                if (self::containsObjectShape($genericArg, $visited)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof UnionTypeNode || $typeNode instanceof IntersectionTypeNode) {
            foreach ($typeNode->types as $member) {
                if (self::containsObjectShape($member, $visited)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof ArrayShapeNode) {
            foreach ($typeNode->items as $item) {
                if (self::containsObjectShape($item->valueType, $visited)) {
                    return true;
                }
            }

            if ($typeNode->unsealedType !== null) {
                if (self::containsObjectShape($typeNode->unsealedType->valueType, $visited)) {
                    return true;
                }

                if ($typeNode->unsealedType->keyType !== null && self::containsObjectShape($typeNode->unsealedType->keyType, $visited)) {
                    return true;
                }
            }

            return false;
        }

        if ($typeNode instanceof ConditionalTypeNode || $typeNode instanceof ConditionalTypeForParameterNode) {
            return self::containsObjectShape($typeNode->if, $visited)
                || self::containsObjectShape($typeNode->else, $visited);
        }

        if ($typeNode instanceof OffsetAccessTypeNode) {
            return self::containsObjectShape($typeNode->type, $visited)
                || self::containsObjectShape($typeNode->offset, $visited);
        }

        return false;
    }

    private static function parameterAllowsNullNatively(Node\Param $param): bool
    {
        if ($param->default instanceof Node\Expr\ConstFetch && strtolower($param->default->name->toString()) === 'null') {
            return true;
        }

        $type = $param->type;
        if ($type instanceof Node\NullableType) {
            return true;
        }

        if ($type instanceof Node\Identifier && strtolower($type->name) === 'null') {
            return true;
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

    /**
     * Traverses statements to identify parameters that are never mutated or passed by reference.
     *
     * @param array<Node\Stmt> $stmts
     * @param array<string, true> $candidateNames
     *
     * @return array<string, true>
     */
    public static function findUnmutatedVariables(array $stmts, array $candidateNames): array
    {
        $unmutated = $candidateNames;

        $visitor = new class ($unmutated) extends NodeVisitorAbstract {
            /**
             * @param array<string, true> $unmutated
             */
            public function __construct(public array &$unmutated)
            {
            }

            public function enterNode(Node $node): ?int
            {
                if ($this->unmutated === []) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($node instanceof Node\Expr\Eval_ || $node instanceof Node\Expr\Include_) {
                    $this->unmutated = [];

                    return NodeTraverser::STOP_TRAVERSAL;
                } elseif ($node instanceof Node\Expr\Assign || $node instanceof Node\Expr\AssignOp) {
                    $this->disqualifyTarget($node->var);
                } elseif ($node instanceof Node\Expr\AssignRef) {
                    $this->disqualifyTarget($node->var);
                    $this->disqualifyTarget($node->expr);
                } elseif (
                    $node instanceof Node\Expr\PreInc
                    || $node instanceof Node\Expr\PostInc
                    || $node instanceof Node\Expr\PreDec
                    || $node instanceof Node\Expr\PostDec
                ) {
                    $this->disqualifyTarget($node->var);
                } elseif ($node instanceof Node\Stmt\Unset_) {
                    foreach ($node->vars as $v) {
                        $this->disqualifyTarget($v);
                    }
                } elseif ($node instanceof Node\Stmt\Foreach_) {
                    $this->disqualifyTarget($node->valueVar);
                    if ($node->keyVar !== null) {
                        $this->disqualifyTarget($node->keyVar);
                    }
                    if ($node->byRef) {
                        $this->disqualifyTarget($node->expr);
                    }
                } elseif ($node instanceof Node\Stmt\Catch_) {
                    if ($node->var !== null && \is_string($node->var->name)) {
                        unset($this->unmutated[$node->var->name]);
                    }
                } elseif ($node instanceof Node\Stmt\Static_) {
                    foreach ($node->vars as $sv) {
                        if (\is_string($sv->var->name)) {
                            unset($this->unmutated[$sv->var->name]);
                        }
                    }
                } elseif ($node instanceof Node\Stmt\Global_) {
                    foreach ($node->vars as $gv) {
                        $this->disqualifyTarget($gv);
                    }
                } elseif ($node instanceof Node\ArrayItem && $node->byRef) {
                    $this->disqualifyTarget($node->value);
                } elseif ($node instanceof Node\Expr\Closure) {
                    foreach ($node->uses as $u) {
                        if ($u->byRef && $u->var instanceof Node\Expr\Variable && \is_string($u->var->name)) {
                            unset($this->unmutated[$u->var->name]);
                        }
                    }
                } elseif ($node instanceof Node\Expr\CallLike) {
                    if (
                        $node instanceof Node\Expr\FuncCall
                        && $node->name instanceof Node\Name
                        && str_starts_with(ltrim($node->name->toString(), '\\'), 'TypePHP\\Internal\\RuntimeTypeChecker::')
                    ) {
                        return null;
                    }

                    if (
                        $node instanceof Node\Expr\StaticCall
                        && $node->class instanceof Node\Name
                        && ltrim($node->class->toString(), '\\') === 'TypePHP\\Internal\\RuntimeTypeChecker'
                    ) {
                        return null;
                    }

                    if (
                        $node instanceof Node\Expr\FuncCall
                        && $node->name instanceof Node\Name
                        && strtolower($node->name->getLast()) === 'extract'
                    ) {
                        $this->unmutated = [];

                        return NodeTraverser::STOP_TRAVERSAL;
                    }

                    if ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
                        $this->disqualifyTarget($node->var);
                    } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Expr) {
                        $this->disqualifyTarget($node->name);
                    }

                    if (! $node->isFirstClassCallable()) {
                        foreach ($node->getArgs() as $arg) {
                            if ($arg instanceof Node\Arg) {
                                $this->disqualifyTarget($arg->value);
                            }
                        }
                    }
                }

                return null;
            }

            private function disqualifyTarget(Node $target): void
            {
                while (
                    $target instanceof Node\Expr\ArrayDimFetch
                    || $target instanceof Node\Expr\PropertyFetch
                    || $target instanceof Node\Expr\NullsafePropertyFetch
                ) {
                    $target = $target->var;
                }

                if ($target instanceof Node\Expr\Variable) {
                    if (\is_string($target->name)) {
                        unset($this->unmutated[$target->name]);
                    } else {
                        $this->unmutated = [];
                    }
                } elseif ($target instanceof Node\Expr\Array_ || $target instanceof Node\Expr\List_) {
                    foreach ($target->items as $item) {
                        if ($item !== null) {
                            $this->disqualifyTarget($item->value);
                        }
                    }
                }
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->unmutated;
    }

    /**
     * @param ?list<string> $lazyParamNames
     */
    public static function buildSelfOutCheckStmt(
        Node\Expr $thisArg,
        bool $needsReturnVars = false,
        bool $useDynamicMethodKey = false,
        bool $isTrait = false,
        ?array $lazyParamNames = null
    ): Node\Stmt\If_ {
        if ($needsReturnVars) {
            $varsArg = new Node\Expr\Variable('_typephpArgs');
        } elseif ($lazyParamNames !== null && $lazyParamNames !== []) {
            $lazyItems = [];
            foreach ($lazyParamNames as $pName) {
                $lazyItems[] = new Node\ArrayItem(
                    new Node\Expr\Variable($pName),
                    new Node\Scalar\String_($pName)
                );
            }
            $varsArg = new Node\Expr\Array_($lazyItems);
        } else {
            $varsArg = new Node\Expr\Array_();
        }

        $checkCall = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkSelfOut'),
            [
                new Node\Arg(new Node\Scalar\MagicConst\Method()),
                new Node\Arg($thisArg),
                new Node\Arg($varsArg),
            ]
        );

        $cacheKeyExpr = $useDynamicMethodKey
            ? new Node\Expr\BinaryOp\Concat(
                new Node\Expr\BinaryOp\Concat(
                    new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class'),
                    new Node\Scalar\String_('::')
                ),
                new Node\Scalar\MagicConst\Function_()
            )
            : new Node\Scalar\MagicConst\Method();

        $noSelfOutFetch = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\Checker\SelfOutChecker'),
            'noSelfOutContractCache'
        );
        $noSelfOutFetch->setAttribute('typephp_checked', true);

        $cond = new Node\Expr\BooleanNot(
            new Node\Expr\Isset_([
                new Node\Expr\ArrayDimFetch($noSelfOutFetch, $cacheKeyExpr),
            ])
        );

        if ($isTrait) {
            $aliasedOriginFetch = new Node\Expr\StaticPropertyFetch(
                new Node\Name\FullyQualified('TypePHP\Internal\Resolver\HierarchyResolver'),
                'aliasedOriginKeyCache'
            );
            $aliasedOriginFetch->setAttribute('typephp_checked', true);

            $isAliasedOriginCheck = new Node\Expr\Isset_([
                new Node\Expr\ArrayDimFetch($aliasedOriginFetch, $cacheKeyExpr),
            ]);

            $cond = new Node\Expr\BinaryOp\BooleanOr($cond, $isAliasedOriginCheck);
        }

        $ifStmt = new Node\Stmt\If_(
            $cond,
            ['stmts' => [new Node\Stmt\Expression($checkCall)]]
        );
        $ifStmt->setAttribute('typephp_injected', true);

        return $ifStmt;
    }

    public static function buildSelfOutGuardExpr(
        Node\Expr $innerExpr,
        Node\Expr $thisArg,
        bool $needsReturnVars = false,
        bool $useDynamicMethodKey = false,
        bool $isTrait = false
    ): Node\Expr {
        $varsArg = $needsReturnVars
            ? new Node\Expr\Variable('_typephpArgs')
            : new Node\Expr\Array_();

        $checkCall = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkSelfOut'),
            [
                new Node\Arg(new Node\Scalar\MagicConst\Method()),
                new Node\Arg($thisArg),
                new Node\Arg($varsArg),
            ]
        );

        $cacheKeyExpr = $useDynamicMethodKey
            ? new Node\Expr\BinaryOp\Concat(
                new Node\Expr\BinaryOp\Concat(
                    new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class'),
                    new Node\Scalar\String_('::')
                ),
                new Node\Scalar\MagicConst\Function_()
            )
            : new Node\Scalar\MagicConst\Method();

        $noSelfOutFetch = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\Checker\SelfOutChecker'),
            'noSelfOutContractCache'
        );
        $noSelfOutFetch->setAttribute('typephp_checked', true);

        $cond = new Node\Expr\BooleanNot(
            new Node\Expr\Isset_([
                new Node\Expr\ArrayDimFetch($noSelfOutFetch, $cacheKeyExpr),
            ])
        );

        if ($isTrait) {
            $aliasedOriginFetch = new Node\Expr\StaticPropertyFetch(
                new Node\Name\FullyQualified('TypePHP\Internal\Resolver\HierarchyResolver'),
                'aliasedOriginKeyCache'
            );
            $aliasedOriginFetch->setAttribute('typephp_checked', true);

            $isAliasedOriginCheck = new Node\Expr\Isset_([
                new Node\Expr\ArrayDimFetch($aliasedOriginFetch, $cacheKeyExpr),
            ]);

            $cond = new Node\Expr\BinaryOp\BooleanOr($cond, $isAliasedOriginCheck);
        }

        return new Node\Expr\Ternary(
            new Node\Expr\BinaryOp\BooleanAnd($cond, $checkCall),
            new Node\Expr\ConstFetch(new Node\Name('null')),
            $innerExpr
        );
    }

    public static function buildGuardedTernaryReturnExpr(
        Node\Expr $exprToWrap,
        Node\Expr $thisArg,
        bool $needsReturnVars = false,
        bool $useDynamicMethodKey = false,
        ?int $line = null,
        bool $isTrait = false
    ): Node\Expr\Ternary {
        $cacheKeyExpr = $useDynamicMethodKey
            ? new Node\Expr\BinaryOp\Concat(
                new Node\Expr\BinaryOp\Concat(
                    new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class'),
                    new Node\Scalar\String_('::')
                ),
                new Node\Scalar\MagicConst\Function_()
            )
            : new Node\Scalar\MagicConst\Method();

        $noReturnFetch = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\Checker\ReturnChecker'),
            'noReturnContractCache'
        );
        $noReturnFetch->setAttribute('typephp_checked', true);

        $retVar = new Node\Expr\Variable('__typephpRet');
        $assignAndFalse = new Node\Expr\BinaryOp\BooleanAnd(
            new Node\Expr\Assign($retVar, $exprToWrap),
            new Node\Expr\ConstFetch(new Node\Name('false'))
        );

        $cacheHitExpr = new Node\Expr\Isset_([new Node\Expr\ArrayDimFetch($noReturnFetch, $cacheKeyExpr)]);

        if ($isTrait) {
            $aliasedOriginFetch = new Node\Expr\StaticPropertyFetch(
                new Node\Name\FullyQualified('TypePHP\Internal\Resolver\HierarchyResolver'),
                'aliasedOriginKeyCache'
            );
            $aliasedOriginFetch->setAttribute('typephp_checked', true);

            $noAliasedOriginExpr = new Node\Expr\BooleanNot(
                new Node\Expr\Isset_([
                    new Node\Expr\ArrayDimFetch($aliasedOriginFetch, $cacheKeyExpr),
                ])
            );

            $cacheHitExpr = new Node\Expr\BinaryOp\BooleanAnd($cacheHitExpr, $noAliasedOriginExpr);
        }

        $fastSkipCond = new Node\Expr\BinaryOp\BooleanOr(
            $assignAndFalse,
            $cacheHitExpr
        );

        $checkCall = self::buildReturnCheckCall(new Node\Expr\Variable('__typephpRet'), $thisArg, $needsReturnVars);
        $slowPath = self::buildTernaryReturnExpr($checkCall, $line);

        return new Node\Expr\Ternary($fastSkipCond, new Node\Expr\Variable('__typephpRet'), $slowPath);
    }

    /**
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool}|null $classContext
     */
    private static function resolveDocComment(
        Node\Stmt\Function_|Node\Stmt\ClassMethod $node,
        ?array $classContext = null,
    ): ?Doc {
        $doc = $node->getDocComment();
        if ($doc !== null) {
            return $doc;
        }

        if ($node->attrGroups !== []) {
            foreach ($node->attrGroups as $group) {
                $groupDoc = $group->getDocComment();
                if ($groupDoc !== null) {
                    return $groupDoc;
                }
            }
        }

        $className = $classContext['name'] ?? null;
        if ($node instanceof Node\Stmt\ClassMethod && $className !== null) {
            $methodName = $node->name->toString();
            if (StubManager::hasMethodStub($className, $methodName)) {
                $stubText = StubManager::getMethodDoc($className, $methodName);
                if ($stubText !== null) {
                    return new Doc($stubText);
                }
            }
        } elseif ($node instanceof Node\Stmt\Function_) {
            $funcName = $node->name->toString();
            if (StubManager::hasFunctionStub($funcName)) {
                $stubText = StubManager::getFunctionDoc($funcName);
                if ($stubText !== null) {
                    return new Doc($stubText);
                }
            }
        }

        return null;
    }

    private static function hasReturnContracts(
        ?TypeNode $returnTypeNode,
        bool $isClassMethod,
        bool $hasInheritance,
        bool $isPrivate,
        bool $isDirectUnitTest = false,
    ): bool {
        if ($isDirectUnitTest && $isClassMethod) {
            return true;
        }

        if ($returnTypeNode !== null) {
            return ! self::isUnconstrainedDocType($returnTypeNode);
        }

        if (! $isClassMethod) {
            return false;
        }

        if (! $hasInheritance) {
            return false;
        }

        return ! $isPrivate;
    }

    /**
     * @param array<string, TypeNode> $resolvedParamTypes
     */
    public static function hasParamDocContracts(array $resolvedParamTypes): bool
    {
        foreach ($resolvedParamTypes as $typeNode) {
            if (! self::isUnconstrainedDocType($typeNode)) {
                return true;
            }
        }

        return false;
    }

    public static function isUnconstrainedDocType(TypeNode $typeNode): bool
    {
        if ($typeNode instanceof IdentifierTypeNode) {
            return strtolower($typeNode->name) === 'mixed';
        }

        if ($typeNode instanceof UnionTypeNode) {
            foreach ($typeNode->types as $member) {
                if ($member instanceof IdentifierTypeNode && strtolower($member->name) === 'mixed') {
                    return true;
                }
            }
        }

        return false;
    }

    private static function resolveThisArg(bool $isClassMethod, Node\Stmt\Function_|Node\Stmt\ClassMethod $node): Node\Expr
    {
        if (! $isClassMethod) {
            return new Node\Expr\ConstFetch(new Node\Name('null'));
        }

        /** @var Node\Stmt\ClassMethod $node */
        return $node->isStatic()
            ? new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class')
            : new Node\Expr\Variable('this');
    }

    public static function isGenerator(Node\Stmt\Function_|Node\Stmt\ClassMethod|Node\Expr\Closure $node): bool
    {
        $visitor = new class () extends NodeVisitorAbstract {
            public bool $isGen = false;

            public function enterNode(Node $n): ?int
            {
                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\Yield_ || $n instanceof Node\Expr\YieldFrom) {
                    $this->isGen = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        /** @var array<Node\Stmt> $stmts */
        $stmts = $node->stmts;
        $traverser->traverse($stmts);

        return $visitor->isGen;
    }

    /**
     * @param array<Node\Param> $params
     * @param array<string, TypeNode> $resolvedParamTypes
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     * @param array<Node\Stmt> $bodyStmts
     *
     * @return array<Node\Stmt>
     */
    private static function buildParamInjections(
        array $params,
        Node\Expr $thisArg,
        bool $isReadonlyClass = false,
        bool $needsReturnVars = false,
        bool $useDynamicMethodKey = false,
        array $resolvedParamTypes = [],
        array $effectiveTemplates = [],
        bool $isTrait = false,
        array $bodyStmts = [],
        bool $useFastCtor2 = false
    ): array {
        $setupScopeStmts = self::buildSetupScopeStmt($params, $thisArg, $needsReturnVars, $useDynamicMethodKey, $isTrait, $useFastCtor2);
        $callableWrappers = self::buildParamWrappers($params, $thisArg, [self::class, 'isCallableCandidate'], 'wrapCallable', $isReadonlyClass, $resolvedParamTypes, $effectiveTemplates, $bodyStmts);
        $iterableWrappers = self::buildParamWrappers($params, $thisArg, [self::class, 'isIterableCandidate'], 'wrapIterable', $isReadonlyClass, $resolvedParamTypes, $effectiveTemplates, $bodyStmts);

        return [...$setupScopeStmts, ...$callableWrappers, ...$iterableWrappers];
    }

    /**
     * @param array<Node\Param> $params
     *
     * @return array<Node\Stmt>
     */
    private static function buildSetupScopeStmt(
        array $params,
        Node\Expr $thisArg,
        bool $needsReturnVars = false,
        bool $useDynamicMethodKey = false,
        bool $isTrait = false,
        bool $useFastCtor2 = false
    ): array {
        $canUseFastCtor2 = $useFastCtor2
            && ! $needsReturnVars
            && \count($params) === 2
            && ! $params[0]->variadic
            && ! $params[1]->variadic
            && $params[0]->var instanceof Node\Expr\Variable
            && \is_string($params[0]->var->name)
            && $params[1]->var instanceof Node\Expr\Variable
            && \is_string($params[1]->var->name);

        $argsAssign = null;
        if ($canUseFastCtor2) {
            /** @var Node\Expr\Variable $p0Var */
            $p0Var = $params[0]->var;
            /** @var Node\Expr\Variable $p1Var */
            $p1Var = $params[1]->var;
            /** @var string $p0Name */
            $p0Name = $p0Var->name;
            /** @var string $p1Name */
            $p1Name = $p1Var->name;

            $checkCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::setupCtor2'),
                [
                    new Node\Arg(new Node\Scalar\MagicConst\Method()),
                    new Node\Arg(new Node\Expr\Variable($p0Name)),
                    new Node\Arg(new Node\Expr\Variable($p1Name)),
                    new Node\Arg($thisArg),
                ]
            );
        } else {
            $arrayItems = [];
            foreach ($params as $param) {
                if ($param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                    $pName = $param->var->name;
                    $arrayItems[] = new Node\ArrayItem(
                        new Node\Expr\Variable($pName),
                        new Node\Scalar\String_($pName)
                    );
                }
            }

            $argsAssign = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('_typephpArgs'),
                    new Node\Expr\Array_($arrayItems)
                )
            );
            $argsAssign->setAttribute('typephp_injected', true);

            $checkCall = new Node\Expr\FuncCall(
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::setupScope'),
                [
                    new Node\Arg(new Node\Scalar\MagicConst\Method()),
                    new Node\Arg(new Node\Expr\Variable('_typephpArgs')),
                    new Node\Arg($thisArg),
                ]
            );
        }

        $throwStmt = self::buildTypeErrorThrowStmt(new Node\Expr\Variable('__typephpScope'));
        $cacheKeyExpr = $useDynamicMethodKey
            ? new Node\Expr\BinaryOp\Concat(
                new Node\Expr\BinaryOp\Concat(
                    new Node\Expr\ClassConstFetch(new Node\Name('static'), 'class'),
                    new Node\Scalar\String_('::')
                ),
                new Node\Scalar\MagicConst\Function_()
            )
            : new Node\Scalar\MagicConst\Method();

        $noParamFetch = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\Checker\ParamChecker'),
            'noParamContractCache'
        );
        $noParamFetch->setAttribute('typephp_checked', true);

        $noParamCacheCheck = new Node\Expr\BooleanNot(
            new Node\Expr\Isset_([
                new Node\Expr\ArrayDimFetch(
                    $noParamFetch,
                    $cacheKeyExpr
                ),
            ])
        );

        $hasTemplatesFetch = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
            'hasMethodTemplatesCache'
        );
        $hasTemplatesFetch->setAttribute('typephp_checked', true);

        $hasTemplatesCheck = new Node\Expr\BinaryOp\Coalesce(
            new Node\Expr\ArrayDimFetch(
                $hasTemplatesFetch,
                $cacheKeyExpr
            ),
            new Node\Expr\ConstFetch(new Node\Name('false'))
        );

        $combinedCondition = new Node\Expr\BinaryOp\BooleanOr($noParamCacheCheck, $hasTemplatesCheck);

        if ($isTrait) {
            $aliasedOriginFetch = new Node\Expr\StaticPropertyFetch(
                new Node\Name\FullyQualified('TypePHP\Internal\Resolver\HierarchyResolver'),
                'aliasedOriginKeyCache'
            );
            $aliasedOriginFetch->setAttribute('typephp_checked', true);

            $isAliasedOriginCheck = new Node\Expr\Isset_([
                new Node\Expr\ArrayDimFetch($aliasedOriginFetch, $cacheKeyExpr),
            ]);

            $combinedCondition = new Node\Expr\BinaryOp\BooleanOr($combinedCondition, $isAliasedOriginCheck);
        }

        if ($canUseFastCtor2) {
            /** @var Node\Expr\Variable $p0Var */
            $p0Var = $params[0]->var;
            /** @var Node\Expr\Variable $p1Var */
            $p1Var = $params[1]->var;
            /** @var string $p0Name */
            $p0Name = $p0Var->name;
            /** @var string $p1Name */
            $p1Name = $p1Var->name;

            $nullConst = static fn (): Node\Expr\ConstFetch => new Node\Expr\ConstFetch(new Node\Name('null'));
            $staticProp = static function (string $fqcn, string $prop): Node\Expr\StaticPropertyFetch {
                $fetch = new Node\Expr\StaticPropertyFetch(new Node\Name\FullyQualified($fqcn), $prop);
                $fetch->setAttribute('typephp_checked', true);

                return $fetch;
            };

            $p0BitExpr = new Node\Expr\Ternary(
                new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_int'), [new Node\Arg(new Node\Expr\Variable($p0Name))]),
                new Node\Scalar\LNumber(0),
                new Node\Expr\Ternary(
                    new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_string'), [new Node\Arg(new Node\Expr\Variable($p0Name))]),
                    new Node\Scalar\LNumber(1),
                    new Node\Scalar\LNumber(4)
                )
            );
            $p1BitExpr = new Node\Expr\Ternary(
                new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_string'), [new Node\Arg(new Node\Expr\Variable($p1Name))]),
                new Node\Scalar\LNumber(0),
                new Node\Expr\Ternary(
                    new Node\Expr\FuncCall(new Node\Name\FullyQualified('is_int'), [new Node\Arg(new Node\Expr\Variable($p1Name))]),
                    new Node\Scalar\LNumber(2),
                    new Node\Scalar\LNumber(4)
                )
            );

            $c2Var = new Node\Expr\Variable('__typephpC2');
            $c2bVar = new Node\Expr\Variable('__typephpC2B');
            $bmVar = new Node\Expr\Variable('__typephpBM');

            $fastCond = new Node\Expr\BinaryOp\BooleanAnd(
                new Node\Expr\BinaryOp\BooleanAnd(
                    new Node\Expr\BinaryOp\BooleanAnd(
                        new Node\Expr\BinaryOp\NotIdentical(
                            new Node\Expr\Assign(
                                $c2Var,
                                new Node\Expr\BinaryOp\Coalesce(
                                    new Node\Expr\ArrayDimFetch(
                                        $staticProp('TypePHP\Internal\RuntimeTypeChecker', 'ctor2FastPool'),
                                        new Node\Scalar\MagicConst\Method()
                                    ),
                                    $nullConst()
                                )
                            ),
                            $nullConst()
                        ),
                        new Node\Expr\BooleanNot($staticProp('TypePHP\Internal\Generics\TemplateManager', 'hasPendingInstantiations'))
                    ),
                    new Node\Expr\BinaryOp\NotIdentical(
                        new Node\Expr\Assign(
                            $c2bVar,
                            new Node\Expr\BinaryOp\Coalesce(
                                new Node\Expr\ArrayDimFetch(
                                    clone $c2Var,
                                    new Node\Expr\BinaryOp\BitwiseOr($p0BitExpr, $p1BitExpr)
                                ),
                                $nullConst()
                            )
                        ),
                        $nullConst()
                    )
                ),
                new Node\Expr\BinaryOp\BooleanAnd(
                    new Node\Expr\BinaryOp\NotIdentical(
                        new Node\Expr\Assign(
                            $bmVar,
                            $staticProp('TypePHP\Internal\Generics\TemplateManager', 'instanceTemplateBindings')
                        ),
                        $nullConst()
                    ),
                    new Node\Expr\BooleanNot(
                        new Node\Expr\Isset_([
                            new Node\Expr\ArrayDimFetch(clone $bmVar, clone $thisArg),
                        ])
                    )
                )
            );

            $fastAssignStmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\ArrayDimFetch(clone $bmVar, clone $thisArg),
                    clone $c2bVar
                )
            );
            $fastAssignStmt->setAttribute('typephp_injected', true);

            $innerIf = new Node\Stmt\If_(
                $fastCond,
                [
                    'stmts' => [$fastAssignStmt],
                    'elseifs' => [
                        new Node\Stmt\ElseIf_(
                            $combinedCondition,
                            [
                                new Node\Stmt\If_(
                                    new Node\Expr\Instanceof_(
                                        new Node\Expr\Assign(new Node\Expr\Variable('__typephpScope'), $checkCall),
                                        new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                                    ),
                                    ['stmts' => [$throwStmt]]
                                ),
                            ]
                        ),
                    ],
                ]
            );
            $innerIf->setAttribute('typephp_injected', true);

            $outerIf = new Node\Stmt\If_(
                new Node\Expr\BinaryOp\BooleanAnd(
                    $staticProp('TypePHP\Internal\RuntimeTypeChecker', 'isEnabled'),
                    $staticProp('TypePHP\Internal\RuntimeTypeChecker', 'paramsEnabled')
                ),
                ['stmts' => [$innerIf]]
            );
            $outerIf->setAttribute('typephp_injected', true);

            return [$outerIf];
        }

        $checkIfStmt = new Node\Stmt\If_(
            $combinedCondition,
            [
                'stmts' => [
                    new Node\Stmt\If_(
                        new Node\Expr\Instanceof_(
                            new Node\Expr\Assign(new Node\Expr\Variable('__typephpScope'), $checkCall),
                            new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                        ),
                        ['stmts' => [$throwStmt]]
                    ),
                ],
            ]
        );
        $checkIfStmt->setAttribute('typephp_injected', true);

        if ($needsReturnVars && $argsAssign !== null) {
            return [$argsAssign, $checkIfStmt];
        }

        if ($argsAssign !== null) {
            $checkIfStmt->stmts = [$argsAssign, ...$checkIfStmt->stmts];
        }

        return [$checkIfStmt];
    }

    /**
     * @param array<string> $byRefParamNames
     *
     * @return array<Node\Stmt>
     */
    public static function buildParamOutCheckStmts(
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
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkParamOut'),
                [
                    new Node\Arg(new Node\Scalar\MagicConst\Method()),
                    new Node\Arg(new Node\Scalar\String_($pName)),
                    new Node\Arg(new Node\Expr\Variable($pName)),
                    new Node\Arg($thisArg),
                    new Node\Arg($varsArg),
                ]
            );

            $ifStmt = new Node\Stmt\If_(
                new Node\Expr\Instanceof_(
                    new Node\Expr\Assign(new Node\Expr\Variable('__typephpErr'), $checkCall),
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                ),
                ['stmts' => [self::buildTypeErrorThrowStmt(new Node\Expr\Variable('__typephpErr'))]]
            );
            $ifStmt->setAttribute('typephp_injected', true);
            $stmts[] = $ifStmt;
        }

        return $stmts;
    }

    /**
     * Checks whether a return expression is guaranteed side-effect-free and cannot throw or mutate state.
     */
    public static function isTrivialPureReturnExpr(Node\Expr $expr): bool
    {
        return ($expr instanceof Node\Expr\Variable && \is_string($expr->name))
            || $expr instanceof Node\Scalar\LNumber
            || $expr instanceof Node\Scalar\DNumber
            || $expr instanceof Node\Scalar\String_
            || ($expr instanceof Node\Expr\ConstFetch && \in_array(strtolower($expr->name->toString()), ['true', 'false', 'null'], true));
    }

    /**
     * Checks whether an expression can legally appear on the right-hand side of a reference assignment (`=&`).
     */
    private static function isReferenceableExpr(Node\Expr $expr): bool
    {
        if ($expr instanceof Node\Expr\Variable || $expr instanceof Node\Expr\StaticPropertyFetch) {
            return true;
        }

        if ($expr instanceof Node\Expr\PropertyFetch) {
            return $expr->var instanceof Node\Expr\New_ || self::isReferenceableExpr($expr->var);
        }

        if ($expr instanceof Node\Expr\ArrayDimFetch) {
            return $expr->dim !== null && self::isReferenceableExpr($expr->var);
        }

        if (
            $expr instanceof Node\Expr\FuncCall
            || $expr instanceof Node\Expr\MethodCall
            || $expr instanceof Node\Expr\StaticCall
        ) {
            return ! $expr->isFirstClassCallable();
        }

        return false;
    }

    /**
     * Hoists a non-trivial return expression into a temporary variable so that it executes
     * once and before @self-out, @param-out, or by-reference return checks.
     *
     * @return list<Node\Stmt>
     */
    public static function hoistReturnExprForExitChecks(Node\Stmt\Return_ $returnNode, bool $byRef = false): array
    {
        $originalExpr = $returnNode->expr;
        if ($originalExpr === null || self::isTrivialPureReturnExpr($originalExpr)) {
            return [];
        }

        $retVar = new Node\Expr\Variable('__typephpRetVal');
        $assign = ($byRef && self::isReferenceableExpr($originalExpr))
            ? new Node\Expr\AssignRef($retVar, $originalExpr)
            : new Node\Expr\Assign($retVar, $originalExpr);

        $stmt = new Node\Stmt\Expression($assign);
        $stmt->setAttribute('typephp_injected', true);

        $returnNode->expr = new Node\Expr\Variable('__typephpRetVal');

        return [$stmt];
    }

    /**
     * Wraps a value return expression with pre-evaluated hoisting and @self-out / @param-out guards
     * as a single expression so Return_ remains a single AST statement with zero line drift.
     *
     * @param array<string> $byRefParams
     */
    public static function wrapReturnExprWithExitGuards(
        ?Node\Expr $originalExpr,
        Node\Expr $resultExpr,
        bool $needsHoist,
        bool $hasSelfOut,
        array $byRefParams,
        Node\Expr $thisArg,
        ?int $line,
        bool $needsReturnVars,
        bool $useDynamicMethodKey,
        bool $isTrait
    ): Node\Expr {
        $guarded = $resultExpr;

        if ($byRefParams !== []) {
            $guarded = self::buildParamOutGuardExpr($byRefParams, $guarded, $thisArg, $line, $needsReturnVars);
        }

        if ($hasSelfOut) {
            $guarded = self::buildSelfOutGuardExpr($guarded, $thisArg, $needsReturnVars, $useDynamicMethodKey, $isTrait);
        }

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
     * @param array<Node\Param> $params
     * @param callable(Node\Param, ?TypeNode, array<string, TemplateTagValueNode>): bool $predicate
     * @param array<string, TypeNode> $resolvedParamTypes
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     * @param array<Node\Stmt> $fnBodyStmts
     *
     * @return array<Node\Stmt>
     */
    private static function buildParamWrappers(
        array $params,
        Node\Expr $thisArg,
        callable $predicate,
        string $wrapperMethod,
        bool $isReadonlyClass = false,
        array $resolvedParamTypes = [],
        array $effectiveTemplates = [],
        array $fnBodyStmts = []
    ): array {
        $wrappers = [];

        foreach ($params as $param) {
            $paramName = $param->var instanceof Node\Expr\Variable && \is_string($param->var->name) ? $param->var->name : '';
            if ($paramName === '') {
                continue;
            }

            if ($wrapperMethod === 'wrapIterable' && $fnBodyStmts !== [] && ! self::isIterableProxySafe($fnBodyStmts, $paramName)) {
                continue;
            }

            $paramTypeNode = $resolvedParamTypes[$paramName] ?? null;

            if ($predicate($param, $paramTypeNode, $effectiveTemplates)) {
                $wrapArgs = [
                    new Node\Arg(new Node\Scalar\MagicConst\Method()),
                    new Node\Arg(new Node\Scalar\String_($paramName)),
                    new Node\Arg(new Node\Expr\Variable($paramName)),
                    new Node\Arg($thisArg),
                ];

                if (
                    $wrapperMethod === 'wrapCallable'
                    && $thisArg instanceof Node\Expr\Variable
                    && $thisArg->name === 'this'
                    && $fnBodyStmts !== []
                ) {
                    $callbackTrust = self::detectTrustedCallbackLoopSource($paramName, $fnBodyStmts);
                    if ($callbackTrust !== null) {
                        $partItems = [];
                        foreach ($callbackTrust[1] as $part) {
                            $partItems[] = new Node\ArrayItem(new Node\Scalar\String_($part));
                        }
                        $wrapArgs[] = new Node\Arg(new Node\Expr\Array_([
                            new Node\ArrayItem(new Node\Scalar\String_($callbackTrust[0])),
                            new Node\ArrayItem(new Node\Expr\Array_($partItems)),
                        ]));
                    }
                }

                $assignExpr = new Node\Expr\Assign(
                    new Node\Expr\Variable($paramName),
                    new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified("TypePHP\Internal\RuntimeTypeChecker::{$wrapperMethod}"),
                        $wrapArgs
                    )
                );

                $expr = new Node\Stmt\Expression($assignExpr);
                $expr->setAttribute('typephp_injected', true);

                $bodyStmts = [$expr];

                $isReadonlyParam = ($param->flags & Node\Stmt\Class_::MODIFIER_READONLY) !== 0;
                $isReadonly = $isReadonlyParam || $isReadonlyClass;

                if ($param->isPromoted() && ! $isReadonly) {
                    $propAssign = new Node\Stmt\Expression(
                        new Node\Expr\Assign(
                            new Node\Expr\PropertyFetch(new Node\Expr\Variable('this'), $paramName),
                            new Node\Expr\Variable($paramName)
                        )
                    );
                    $propAssign->setAttribute('typephp_injected', true);
                    $bodyStmts[] = $propAssign;
                }

                $guardCond = null;
                if ($wrapperMethod === 'wrapIterable' && self::paramMayBeArray($param)) {
                    $guardCond = new Node\Expr\Instanceof_(
                        new Node\Expr\Variable($paramName),
                        new Node\Name\FullyQualified('Traversable')
                    );
                } elseif ($wrapperMethod === 'wrapCallable') {
                    if (self::paramCallableMustBeClosure($param, $paramTypeNode)) {
                        $guardCond = new Node\Expr\Instanceof_(
                            new Node\Expr\Variable($paramName),
                            new Node\Name\FullyQualified('Closure')
                        );
                    } elseif (self::paramMayBeNull($param)) {
                        $guardCond = new Node\Expr\BinaryOp\NotIdentical(
                            new Node\Expr\Variable($paramName),
                            new Node\Expr\ConstFetch(new Node\Name('null'))
                        );
                    }
                }

                if ($guardCond !== null) {
                    $ifStmt = new Node\Stmt\If_($guardCond, ['stmts' => $bodyStmts]);
                    $ifStmt->setAttribute('typephp_injected', true);
                    $wrappers[] = $ifStmt;
                } else {
                    foreach ($bodyStmts as $stmt) {
                        $wrappers[] = $stmt;
                    }
                }
            }
        }

        return $wrappers;
    }

    /**
     * Determines whether replacing an iterable parameter with IteratorProxy preserves runtime
     * transparency (never breaks instanceof, array/property access, reflection, or Copy-on-Write delegation).
     *
     * @param array<Node\Stmt> $stmts
     */
    public static function isIterableProxySafe(array $stmts, string $paramName): bool
    {
        if ($stmts === []) {
            return true;
        }

        $visitor = new class ($paramName) extends NodeVisitorAbstract {
            private const PROXY_SAFE_INTERFACES = [
                'traversable' => true,
                'iterator' => true,
                'outeriterator' => true,
                'countable' => true,
            ];

            private const IDENTITY_INSPECTION_FUNCTIONS = [
                'is_a' => true,
                'is_subclass_of' => true,
                'get_class' => true,
                'get_debug_type' => true,
                'method_exists' => true,
                'property_exists' => true,
                'spl_object_id' => true,
                'spl_object_hash' => true,
                'class_implements' => true,
                'class_parents' => true,
                'class_uses' => true,
            ];

            private const DIRECT_ITERATION_FUNCTIONS = [
                'iterator_to_array' => true,
                'iterator_count' => true,
                'iterator_apply' => true,
            ];

            public bool $unsafe = false;

            public bool $hasDirectIteration = false;

            public bool $isPassedToCall = false;

            public function __construct(private string $paramName)
            {
            }

            public function enterNode(Node $n): ?int
            {
                if ($this->unsafe) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod || $n instanceof Node\Stmt\Class_) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction) {
                    foreach ($n->params as $p) {
                        if ($p->var instanceof Node\Expr\Variable && $p->var->name === $this->paramName) {
                            return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                        }
                    }

                    return null;
                }

                if ($n instanceof Node\Expr\Instanceof_ && $this->isTargetVar($n->expr)) {
                    if ($n->class instanceof Node\Name) {
                        $lower = strtolower($n->class->getLast());
                        if (! isset(self::PROXY_SAFE_INTERFACES[$lower])) {
                            $this->unsafe = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }
                    } else {
                        $this->unsafe = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                } elseif (
                    ($n instanceof Node\Expr\PropertyFetch || $n instanceof Node\Expr\NullsafePropertyFetch || $n instanceof Node\Expr\ArrayDimFetch)
                    && $this->isTargetVar($n->var)
                ) {
                    $this->unsafe = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                } elseif ($n instanceof Node\Expr\AssignRef && ($this->isTargetVar($n->var) || $this->isTargetVar($n->expr))) {
                    $this->unsafe = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                } elseif ($n instanceof Node\Stmt\Foreach_ && $this->isTargetVar($n->expr)) {
                    $this->hasDirectIteration = true;
                } elseif ($n instanceof Node\Expr\YieldFrom && $this->isTargetVar($n->expr)) {
                    $this->hasDirectIteration = true;
                } elseif ($n instanceof Node\Expr\CallLike && ! $n->isFirstClassCallable()) {
                    $hasTargetArg = false;
                    foreach ($n->getArgs() as $arg) {
                        if ($this->isTargetVar($arg->value)) {
                            $hasTargetArg = true;

                            break;
                        }
                    }

                    if ($hasTargetArg) {
                        if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) {
                            $funcLower = strtolower($n->name->getLast());
                            if (isset(self::IDENTITY_INSPECTION_FUNCTIONS[$funcLower])) {
                                $this->unsafe = true;

                                return NodeTraverser::STOP_TRAVERSAL;
                            }
                            if (isset(self::DIRECT_ITERATION_FUNCTIONS[$funcLower])) {
                                $this->hasDirectIteration = true;

                                return null;
                            }
                        }

                        $this->isPassedToCall = true;
                    }
                }

                return null;
            }

            private function isTargetVar(Node $node): bool
            {
                return $node instanceof Node\Expr\Variable && $node->name === $this->paramName;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return ! $visitor->unsafe && ($visitor->hasDirectIteration || ! $visitor->isPassedToCall);
    }

    public static function paramMayBeNull(Node\Param $param): bool
    {
        if ($param->default instanceof Node\Expr\ConstFetch && strtolower($param->default->name->toString()) === 'null') {
            return true;
        }

        $type = $param->type;
        if ($type === null || $type instanceof Node\NullableType) {
            return true;
        }

        if ($type instanceof Node\Identifier) {
            return \in_array(strtolower($type->name), ['mixed', 'null'], true);
        }

        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $t) {
                if ($t instanceof Node\Identifier && \in_array(strtolower($t->name), ['mixed', 'null'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function paramMayBeArray(Node\Param $param): bool
    {
        $type = $param->type;
        if ($type === null) {
            return true;
        }

        while ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        if ($type instanceof Node\Identifier) {
            return \in_array(strtolower($type->name), ['array', 'iterable', 'mixed'], true);
        }

        if ($type instanceof Node\UnionType) {
            foreach ($type->types as $t) {
                if ($t instanceof Node\Identifier && \in_array(strtolower($t->name), ['array', 'iterable', 'mixed'], true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     */
    public static function isCallableCandidate(
        Node\Param $param,
        ?TypeNode $resolvedParamType = null,
        array $effectiveTemplates = []
    ): bool {
        if (self::typeMatchesName($param->type, self::CALLABLE_TYPES)) {
            return true;
        }

        if ($resolvedParamType !== null) {
            return self::typeNodeContainsCallable($resolvedParamType, $effectiveTemplates);
        }

        $paramDoc = $param->getDocComment()?->getText() ?? '';
        if ($paramDoc !== '') {
            return str_contains($paramDoc, 'callable') || str_contains($paramDoc, 'Closure');
        }

        return false;
    }

    /**
     * @param array<string, TemplateTagValueNode> $effectiveTemplates
     */
    public static function isIterableCandidate(
        Node\Param $param,
        ?TypeNode $resolvedParamType = null,
        array $effectiveTemplates = []
    ): bool {
        if (self::typeMatchesName($param->type, self::ITERABLE_TYPES)) {
            return true;
        }

        if ($resolvedParamType !== null) {
            return self::typeNodeContainsIterable($resolvedParamType, $effectiveTemplates);
        }

        $paramDoc = $param->getDocComment()?->getText() ?? '';
        if ($paramDoc !== '') {
            return (bool) preg_match('/\b(?:iterable|Traversable|Generator|Iterator|IteratorAggregate)\b/i', $paramDoc);
        }

        return false;
    }

    /**
     * Checks whether a parameter's native type and PHPDoc guarantee that only \Closure
     * instances (never callable strings/arrays/invokable objects or list<callable>) require wrapCallable().
     */
    private static function paramCallableMustBeClosure(Node\Param $param, ?TypeNode $paramTypeNode): bool
    {
        $type = $param->type;
        if ($type === null) {
            return false;
        }

        $hasClosure = false;
        $hasArrayOrIterable = false;
        $members = $type instanceof Node\UnionType
            ? $type->types
            : ($type instanceof Node\NullableType ? [$type->type] : [$type]);

        foreach ($members as $member) {
            if ($member instanceof Node\Name) {
                if (strtolower($member->getLast()) === 'closure') {
                    $hasClosure = true;

                    continue;
                }

                return false;
            }

            if ($member instanceof Node\Identifier) {
                $lower = strtolower($member->name);
                if ($lower === 'array' || $lower === 'iterable') {
                    $hasArrayOrIterable = true;

                    continue;
                }
                if ($lower === 'null' || $lower === 'int' || $lower === 'float' || $lower === 'bool' || $lower === 'true' || $lower === 'false') {
                    continue;
                }

                return false;
            }

            return false;
        }

        if (! $hasClosure) {
            return false;
        }

        if (! $hasArrayOrIterable) {
            return true;
        }

        if ($paramTypeNode === null) {
            return false;
        }

        // Only guard with instanceof \Closure when the PHPDoc is not a collection of callables (e.g. list<callable>)
        return ! self::typeNodeContainsCollectionOfCallables($paramTypeNode);
    }

    private static function typeNodeContainsCollectionOfCallables(TypeNode $node): bool
    {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof ArrayTypeNode) {
            return self::typeNodeContainsCallable($node->type, []);
        }

        if ($node instanceof GenericTypeNode) {
            $base = strtolower((string) $node->type);
            if (\in_array($base, ['array', 'list', 'iterable', 'non-empty-array', 'non-empty-list'], true)) {
                foreach ($node->genericTypes as $gt) {
                    if (self::typeNodeContainsCallable($gt, [])) {
                        return true;
                    }
                }
            }

            return false;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $member) {
                if (self::typeNodeContainsCollectionOfCallables($member)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, true> $visited
     */
    private static function typeNodeContainsCallable(TypeNode $node, array $templates, array $visited = []): bool
    {
        while ($node instanceof NullableTypeNode || $node instanceof ArrayTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof CallableTypeNode) {
            return true;
        }

        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower(ltrim($node->name, '\\'));
            if (\in_array($lower, ['callable', 'closure', 'pure-callable', 'static-closure', 'static-pure-closure'], true)) {
                return true;
            }

            if (isset($templates[$node->name]) && ! isset($visited[$node->name]) && $templates[$node->name]->bound !== null) {
                $visited[$node->name] = true;

                return self::typeNodeContainsCallable($templates[$node->name]->bound, $templates, $visited);
            }

            return false;
        }

        if ($node instanceof GenericTypeNode) {
            if (self::typeNodeContainsCallable($node->type, $templates, $visited)) {
                return true;
            }
            foreach ($node->genericTypes as $gt) {
                if (self::typeNodeContainsCallable($gt, $templates, $visited)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $member) {
                if (self::typeNodeContainsCallable($member, $templates, $visited)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof ConditionalTypeNode || $node instanceof ConditionalTypeForParameterNode) {
            return self::typeNodeContainsCallable($node->if, $templates, $visited)
                || self::typeNodeContainsCallable($node->else, $templates, $visited);
        }

        return false;
    }

    /**
     * @param array<string, TemplateTagValueNode> $templates
     * @param array<string, true> $visited
     */
    private static function typeNodeContainsIterable(TypeNode $node, array $templates, array $visited = []): bool
    {
        while ($node instanceof NullableTypeNode) {
            $node = $node->type;
        }

        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower(ltrim($node->name, '\\'));
            if (isset(self::ITERABLE_TYPES[$lower])) {
                return true;
            }

            if (isset($templates[$node->name]) && ! isset($visited[$node->name]) && $templates[$node->name]->bound !== null) {
                $visited[$node->name] = true;

                return self::typeNodeContainsIterable($templates[$node->name]->bound, $templates, $visited);
            }

            return false;
        }

        if ($node instanceof GenericTypeNode) {
            return self::typeNodeContainsIterable($node->type, $templates, $visited);
        }

        if ($node instanceof UnionTypeNode || $node instanceof IntersectionTypeNode) {
            foreach ($node->types as $member) {
                if (self::typeNodeContainsIterable($member, $templates, $visited)) {
                    return true;
                }
            }

            return false;
        }

        if ($node instanceof ConditionalTypeNode || $node instanceof ConditionalTypeForParameterNode) {
            return self::typeNodeContainsIterable($node->if, $templates, $visited)
                || self::typeNodeContainsIterable($node->else, $templates, $visited);
        }

        return false;
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $baseAliases
     * @param array<string, array<string, TypeNode|GenericTypeAlias>> $localClassAliases
     * @param array<string, array{doc: string, ns: string}> $localFunctionDocs
     * @param array<string, array<string, array{doc: string, ns: string}>> $localMethodDocs
     * @param array<string, true> $visited
     *
     * @return array<string, TypeNode|GenericTypeAlias>
     */
    public static function mergeDocblockAliases(
        PhpDocNode $phpDocNode,
        array $baseAliases,
        string $currentFile,
        ?string $currentNamespace,
        array $localClassAliases = [],
        array $localFunctionDocs = [],
        array $localMethodDocs = [],
        array $visited = []
    ): array {
        $aliases = $baseAliases;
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

                $sourceName = (string) $importTag->importedFrom;

                if (str_starts_with($sourceName, DocblockNormalizer::FUNCTION_IMPORT_PREFIX)) {
                    $fnTarget = substr($sourceName, \strlen(DocblockNormalizer::FUNCTION_IMPORT_PREFIX));
                    $resolvedFn = $currentFile !== ''
                        ? SpecialTypeResolver::resolveFunctionNameForFile($fnTarget, $currentFile, $currentNamespace)
                        : ($currentNamespace !== null && $currentNamespace !== '' && ! str_starts_with($fnTarget, '\\')
                            ? $currentNamespace . '\\' . $fnTarget
                            : ltrim($fnTarget, '\\'));

                    $sourceAliases = ContractVisitor::resolveFunctionAliasesNoAutoload(
                        $resolvedFn,
                        $localFunctionDocs,
                        $visited,
                        $currentFile,
                        $currentNamespace
                    );
                    if (isset($sourceAliases[$importTag->importedAlias])) {
                        $aliases[$localName] = $sourceAliases[$importTag->importedAlias];
                    }

                    continue;
                }

                if (str_contains($sourceName, DocblockNormalizer::METHOD_IMPORT_SEPARATOR)) {
                    [$classPart, $methodName] = explode(DocblockNormalizer::METHOD_IMPORT_SEPARATOR, $sourceName, 2);
                    $sourceFqcn = self::resolveAstImportClassName($classPart, $currentFile, $currentNamespace);
                    $sourceAliases = ContractVisitor::resolveMethodAliasesNoAutoload(
                        $sourceFqcn,
                        $methodName,
                        $localClassAliases,
                        $localMethodDocs,
                        $visited,
                        $currentFile,
                        $currentNamespace
                    );
                    if (isset($sourceAliases[$importTag->importedAlias])) {
                        $aliases[$localName] = $sourceAliases[$importTag->importedAlias];
                    }

                    continue;
                }

                $sourceFqcn = self::resolveAstImportClassName($sourceName, $currentFile, $currentNamespace);
                $sourceAliases = ContractVisitor::resolveClassAliasesNoAutoload(
                    $sourceFqcn,
                    $localClassAliases,
                    $visited,
                    $currentFile,
                    $currentNamespace
                );
                if (isset($sourceAliases[$importTag->importedAlias])) {
                    $aliases[$localName] = $sourceAliases[$importTag->importedAlias];
                }
            }
        }

        DocblockExtractor::wireGenericAliasScopes($aliases);

        foreach ($aliases as $name => $type) {
            if (! ($type instanceof TypeNode)) {
                continue;
            }

            $substituted = DocblockParser::substituteAliases($type, $aliases, [$name => true]);
            if (
                $substituted instanceof IdentifierTypeNode
                && $substituted->getAttribute('typephp_recursive_alias_name') !== null
            ) {
                $substituted = new IdentifierTypeNode('mixed');
            }
            $aliases[$name] = $substituted;
        }

        foreach ($aliases as $name => $type) {
            if ($type instanceof TypeNode) {
                $aliases[$name] = DocblockParser::bindRecursiveAliases($type, $aliases);
            }
        }

        return $aliases;
    }

    private static function resolveAstImportClassName(string $sourceName, string $currentFile, ?string $currentNamespace): string
    {
        if (str_starts_with($sourceName, '\\')) {
            return ltrim($sourceName, '\\');
        }

        $sourceFqcn = $currentFile !== ''
            ? SpecialTypeResolver::resolveFqcnForFile($sourceName, $currentFile, false, $currentNamespace)
            : $sourceName;

        if (
            $sourceFqcn === $sourceName
            && $currentNamespace !== null
            && $currentNamespace !== ''
            && ! str_contains($sourceName, '\\')
            && ! class_exists($sourceName, false)
            && ! interface_exists($sourceName, false)
            && ! trait_exists($sourceName, false)
            && ! enum_exists($sourceName, false)
        ) {
            return $currentNamespace . '\\' . $sourceName;
        }

        return $sourceFqcn;
    }

    /**
     * @param array<string, true> $targetNames
     */
    private static function typeMatchesName(Node\Identifier|Node\Name|Node\ComplexType|null $type, array $targetNames): bool
    {
        while ($type instanceof Node\NullableType) {
            $type = $type->type;
        }

        if ($type instanceof Node\Identifier) {
            return isset($targetNames[strtolower($type->name)]);
        }
        if ($type instanceof Node\Name) {
            return isset($targetNames[strtolower($type->getLast())]);
        }
        if ($type instanceof Node\UnionType || $type instanceof Node\IntersectionType) {
            foreach ($type->types as $t) {
                if (self::typeMatchesName($t, $targetNames)) {
                    return true;
                }
            }
        }

        return false;
    }

    public static function buildTypeErrorThrowExpr(Node\Expr $errorVar, ?int $line = null): Node\Expr\Throw_
    {
        $args = [
            new Node\Arg(
                new Node\Expr\New_(
                    new Node\Name\FullyQualified('TypePHP\Exception\TypeError'),
                    [
                        new Node\Arg(
                            new Node\Expr\MethodCall($errorVar, 'getMessage')
                        ),
                    ]
                )
            ),
        ];

        if ($line !== null) {
            $args[] = new Node\Arg(new Node\Scalar\LNumber($line));
        }

        return new Node\Expr\Throw_(
            new Node\Expr\StaticCall(
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorFactory'),
                'prepareException',
                $args
            )
        );
    }

    public static function buildTypeErrorThrowStmt(Node\Expr $errorVar, ?int $line = null): Node\Stmt\Expression
    {
        return new Node\Stmt\Expression(self::buildTypeErrorThrowExpr($errorVar, $line));
    }

    public static function buildReturnCheckCall(Node\Expr $exprToWrap, Node\Expr $thisArg, bool $needsReturnVars = false): Node\Expr\FuncCall
    {
        $varsArg = $needsReturnVars
            ? new Node\Expr\Variable('_typephpArgs')
            : new Node\Expr\Array_();

        return new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkReturn'),
            [
                new Node\Arg(new Node\Scalar\MagicConst\Method()),
                new Node\Arg($exprToWrap),
                new Node\Arg($thisArg),
                new Node\Arg($varsArg),
            ]
        );
    }

    /**
     * @return array<Node\Stmt>
     */
    public static function buildVoidReturnGuard(Node\Expr\FuncCall $checkCall): array
    {
        $ifStmt = new Node\Stmt\If_(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(new Node\Expr\Variable('__typephpRet'), $checkCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            ['stmts' => [self::buildTypeErrorThrowStmt(new Node\Expr\Variable('__typephpRet'))]]
        );
        $ifStmt->setAttribute('typephp_injected', true);

        $retStmt = new Node\Stmt\Return_(null);
        $retStmt->setAttribute('typephp_injected', true);

        return [$ifStmt, $retStmt];
    }

    /**
     * @return array<Node\Stmt>
     */
    public static function buildByRefReturnGuard(Node\Expr\FuncCall $checkCall, Node\Stmt\Return_ $returnStmt, ?int $line = null): array
    {
        $ifStmt = new Node\Stmt\If_(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(new Node\Expr\Variable('__typephpRet'), $checkCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            ['stmts' => [self::buildTypeErrorThrowStmt(new Node\Expr\Variable('__typephpRet'), $line)]]
        );
        $ifStmt->setAttribute('typephp_injected', true);

        return [$ifStmt, $returnStmt];
    }

    public static function buildTernaryReturnExpr(Node\Expr\FuncCall $checkCall, ?int $line = null): Node\Expr\Ternary
    {
        return new Node\Expr\Ternary(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign(new Node\Expr\Variable('__typephpRet'), $checkCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            self::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpRet'), $line),
            new Node\Expr\Variable('__typephpRet')
        );
    }

    /**
     * @param array<string> $byRefParamNames
     */
    public static function buildParamOutGuardExpr(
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
                new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkParamOut'),
                [
                    new Node\Arg(new Node\Scalar\MagicConst\Method()),
                    new Node\Arg(new Node\Scalar\String_($pName)),
                    new Node\Arg(new Node\Expr\Variable($pName)),
                    new Node\Arg($thisArg),
                    new Node\Arg($varsArg),
                ]
            );

            $expr = new Node\Expr\Ternary(
                new Node\Expr\Instanceof_(
                    new Node\Expr\Assign(new Node\Expr\Variable('__typephpErr'), $checkCall),
                    new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                ),
                self::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpErr'), $line),
                $expr
            );
        }

        return $expr;
    }

    public static function isTrivialPureYieldKeyExpr(Node\Expr $expr): bool
    {
        return ($expr instanceof Node\Expr\Variable && \is_string($expr->name))
            || $expr instanceof Node\Scalar\LNumber
            || $expr instanceof Node\Scalar\String_;
    }

    public static function buildInlineYieldCheckExpr(Node\Expr $keyExpr, Node\Expr $valExpr): Node\Expr
    {
        $op = static fn (): Node\Expr\Variable => new Node\Expr\Variable('__typephpYldOp');
        $is = static fn (string $fn, Node\Expr $arg): Node\Expr\FuncCall => new Node\Expr\FuncCall(
            new Node\Name\FullyQualified($fn),
            [new Node\Arg(clone $arg)]
        );
        $or = static fn (Node\Expr $a, Node\Expr $b): Node\Expr\BinaryOp\BooleanOr => new Node\Expr\BinaryOp\BooleanOr($a, $b);
        $and = static fn (Node\Expr $a, Node\Expr $b): Node\Expr\BinaryOp\BooleanAnd => new Node\Expr\BinaryOp\BooleanAnd($a, $b);
        $nullConst = static fn (): Node\Expr\ConstFetch => new Node\Expr\ConstFetch(new Node\Name('null'));
        $zero = static fn (): Node\Scalar\LNumber => new Node\Scalar\LNumber(0);
        $dim = static fn (int $idx): Node\Expr\ArrayDimFetch => new Node\Expr\ArrayDimFetch($op(), new Node\Scalar\LNumber($idx));

        $isNonNegativeIntKeyLiteral = $keyExpr instanceof Node\Scalar\LNumber && $keyExpr->value >= 0;

        $keyArms = $isNonNegativeIntKeyLiteral ? [] : [
            new Node\MatchArm([new Node\Scalar\LNumber(0)], new Node\Expr\ConstFetch(new Node\Name('true'))),
            new Node\MatchArm([new Node\Scalar\LNumber(1)], $or($is('is_int', $keyExpr), $is('is_string', $keyExpr))),
            new Node\MatchArm([new Node\Scalar\LNumber(2)], $is('is_int', $keyExpr)),
            new Node\MatchArm([new Node\Scalar\LNumber(3)], $is('is_string', $keyExpr)),
            new Node\MatchArm([new Node\Scalar\LNumber(4)], $and($is('is_int', $keyExpr), new Node\Expr\BinaryOp\GreaterOrEqual(clone $keyExpr, $zero()))),
            new Node\MatchArm(
                [new Node\Scalar\LNumber(5)],
                $or(
                    $or($or($is('is_string', $keyExpr), $is('is_int', $keyExpr)), $or($is('is_bool', $keyExpr), $is('is_float', $keyExpr))),
                    $is('is_object', $keyExpr)
                )
            ),
            new Node\MatchArm(null, new Node\Expr\ConstFetch(new Node\Name('false'))),
        ];

        if ($isNonNegativeIntKeyLiteral) {
            // Key bits 0 (none), 1 (array-key), 2 (int), 4 (non-negative-int), 5 (map-key) all accept non-negative int; only 3 (string) fails.
            $intKeyCheck = new Node\Expr\BinaryOp\NotIdentical(
                new Node\Expr\BinaryOp\BitwiseAnd($op(), new Node\Scalar\LNumber(7)),
                new Node\Scalar\LNumber(3)
            );
        } else {
            $intKeyCheck = new Node\Expr\Match_(
                new Node\Expr\BinaryOp\BitwiseAnd($op(), new Node\Scalar\LNumber(7)),
                $keyArms
            );
            $intKeyCheck->setAttribute('typephp_inline', true);
        }

        $valMatch = new Node\Expr\Match_(
            new Node\Expr\BinaryOp\ShiftRight($op(), new Node\Scalar\LNumber(3)),
            [
                new Node\MatchArm([new Node\Scalar\LNumber(0)], new Node\Expr\ConstFetch(new Node\Name('true'))),
                new Node\MatchArm([new Node\Scalar\LNumber(1)], $is('is_int', $valExpr)),
                new Node\MatchArm([new Node\Scalar\LNumber(2)], $is('is_string', $valExpr)),
                new Node\MatchArm([new Node\Scalar\LNumber(3)], $is('is_bool', $valExpr)),
                new Node\MatchArm([new Node\Scalar\LNumber(4)], $or($is('is_float', $valExpr), $is('is_int', $valExpr))),
                new Node\MatchArm([new Node\Scalar\LNumber(5)], $is('is_object', $valExpr)),
                new Node\MatchArm([new Node\Scalar\LNumber(6)], $is('is_array', $valExpr)),
                new Node\MatchArm([new Node\Scalar\LNumber(7)], $or($is('is_int', $valExpr), $is('is_string', $valExpr))),
                new Node\MatchArm(
                    [new Node\Scalar\LNumber(8)],
                    $or(
                        $or($or($is('is_string', $valExpr), $is('is_int', $valExpr)), $or($is('is_bool', $valExpr), $is('is_float', $valExpr))),
                        $is('is_object', $valExpr)
                    )
                ),
                new Node\MatchArm([new Node\Scalar\LNumber(9)], $or(new Node\Expr\BinaryOp\Identical(clone $valExpr, $nullConst()), $is('is_int', $valExpr))),
                new Node\MatchArm([new Node\Scalar\LNumber(10)], $or(new Node\Expr\BinaryOp\Identical(clone $valExpr, $nullConst()), $is('is_string', $valExpr))),
                new Node\MatchArm([new Node\Scalar\LNumber(11)], $and($is('is_int', $valExpr), new Node\Expr\BinaryOp\Greater(clone $valExpr, $zero()))),
                new Node\MatchArm([new Node\Scalar\LNumber(12)], $and($is('is_int', $valExpr), new Node\Expr\BinaryOp\GreaterOrEqual(clone $valExpr, $zero()))),
                new Node\MatchArm([new Node\Scalar\LNumber(13)], $and($is('is_string', $valExpr), new Node\Expr\BinaryOp\NotIdentical(clone $valExpr, new Node\Scalar\String_('')))),
                new Node\MatchArm(null, new Node\Expr\ConstFetch(new Node\Name('false'))),
            ]
        );
        $valMatch->setAttribute('typephp_inline', true);

        $strBranch = $isNonNegativeIntKeyLiteral
            ? new Node\Expr\Instanceof_(clone $valExpr, $op())
            : $and(
                new Node\Expr\Instanceof_(clone $valExpr, $op()),
                $or($is('is_int', $keyExpr), $is('is_string', $keyExpr))
            );

        if ($isNonNegativeIntKeyLiteral) {
            $arrKeyCheck = new Node\Expr\BinaryOp\NotIdentical($dim(1), new Node\Scalar\LNumber(3));
        } else {
            $arrKeyCheck = new Node\Expr\Match_($dim(1), array_map(static fn (Node\MatchArm $arm): Node\MatchArm => clone $arm, $keyArms));
            $arrKeyCheck->setAttribute('typephp_inline', true);
        }

        $fallbackClassesProp = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\Generics\TemplateManager'),
            'fallbackBoundClasses'
        );
        $fallbackClassesProp->setAttribute('typephp_checked', true);

        $fallbackTemplatesProp = new Node\Expr\StaticPropertyFetch(
            new Node\Name\FullyQualified('TypePHP\Internal\Generics\TemplateManager'),
            'fallbackBoundTemplates'
        );
        $fallbackTemplatesProp->setAttribute('typephp_checked', true);

        $ybVar = static fn (): Node\Expr\Variable => new Node\Expr\Variable('__typephpYB');
        $valClassExpr = new Node\Expr\ClassConstFetch(clone $valExpr, 'class');

        $notFallbackCheck = $or(
            new Node\Expr\BooleanNot(new Node\Expr\Isset_([new Node\Expr\ArrayDimFetch($fallbackClassesProp, $valClassExpr)])),
            $or(
                new Node\Expr\BinaryOp\Identical($fallbackTemplatesProp, $nullConst()),
                new Node\Expr\BooleanNot(new Node\Expr\Isset_([new Node\Expr\ArrayDimFetch(clone $fallbackTemplatesProp, clone $valExpr)]))
            )
        );

        $bindingMatch = $or(
            new Node\Expr\BinaryOp\Identical($ybVar(), $dim(7)),
            $and(
                new Node\Expr\BinaryOp\Identical(
                    new Node\Expr\BinaryOp\Coalesce(new Node\Expr\ArrayDimFetch($ybVar(), $dim(3)), $nullConst()),
                    $dim(4)
                ),
                $or(
                    new Node\Expr\BinaryOp\Identical($dim(0), new Node\Scalar\LNumber(1)),
                    new Node\Expr\BinaryOp\Identical(
                        new Node\Expr\BinaryOp\Coalesce(new Node\Expr\ArrayDimFetch($ybVar(), $dim(5)), $nullConst()),
                        $dim(6)
                    )
                )
            )
        );

        $genericCheck = $and(
            $notFallbackCheck,
            $and(
                new Node\Expr\BinaryOp\NotIdentical(
                    new Node\Expr\Assign(
                        $ybVar(),
                        new Node\Expr\BinaryOp\Coalesce(
                            new Node\Expr\ArrayDimFetch($dim(8), clone $valExpr),
                            $nullConst()
                        )
                    ),
                    $nullConst()
                ),
                $bindingMatch
            )
        );

        $arrBranch = $and(
            $is('is_array', $op()),
            $and(
                $arrKeyCheck,
                $and(
                    new Node\Expr\Instanceof_(clone $valExpr, $dim(2)),
                    $or(new Node\Expr\BinaryOp\Identical($dim(0), $zero()), $genericCheck)
                )
            )
        );

        return $or(
            new Node\Expr\BinaryOp\Identical($op(), $zero()),
            new Node\Expr\Ternary(
                $is('is_int', $op()),
                $and($intKeyCheck, $valMatch),
                new Node\Expr\Ternary($is('is_string', $op()), $strBranch, $arrBranch)
            )
        );
    }

    /**
     * @param array<string> $byRefParams
     */
    public static function buildWrappedYieldNode(
        Node\Expr\Yield_ $n,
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

                    if ($n->value !== null && ! self::isTrivialPureReturnExpr($n->value)) {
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

                    if ($n->value !== null && ! self::isTrivialPureReturnExpr($n->value)) {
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

                    if ($n->value !== null && ! self::isTrivialPureReturnExpr($n->value)) {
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
                self::exprMayMutateVar($n->key)
                || ($useHoistedYieldOp && (! self::isTrivialPureYieldKeyExpr($n->key) || ($n->value !== null && self::exprMayMutateVar($n->value))))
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
                if (self::isTrivialPureReturnExpr($rawValExpr)) {
                    $checkYieldCall = new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkYield'),
                        [
                            new Node\Arg(new Node\Scalar\MagicConst\Method()),
                            new Node\Arg(clone $checkKeyExpr),
                            new Node\Arg($rawValExpr),
                            new Node\Arg($thisArg),
                            new Node\Arg($scopeArg),
                        ]
                    );
                    $slowYield = new Node\Expr\Ternary(
                        new Node\Expr\Instanceof_(
                            new Node\Expr\Assign(new Node\Expr\Variable('__typephpYld'), $checkYieldCall),
                            new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                        ),
                        self::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpYld'), $n->getStartLine()),
                        new Node\Expr\Variable('__typephpYld')
                    );

                    $n->value = new Node\Expr\Ternary(
                        self::buildInlineYieldCheckExpr($checkKeyExpr, $rawValExpr),
                        clone $rawValExpr,
                        $slowYield
                    );
                } else {
                    $valTemp = new Node\Expr\Variable('__typephpYldV' . $yieldKeyIndex);
                    $checkYieldCall = new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkYield'),
                        [
                            new Node\Arg(new Node\Scalar\MagicConst\Method()),
                            new Node\Arg(clone $checkKeyExpr),
                            new Node\Arg(clone $valTemp),
                            new Node\Arg($thisArg),
                            new Node\Arg($scopeArg),
                        ]
                    );
                    $slowYield = new Node\Expr\Ternary(
                        new Node\Expr\Instanceof_(
                            new Node\Expr\Assign(new Node\Expr\Variable('__typephpYld'), $checkYieldCall),
                            new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
                        ),
                        self::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpYld'), $n->getStartLine()),
                        new Node\Expr\Variable('__typephpYld')
                    );

                    $assignAndFalse = new Node\Expr\BinaryOp\BooleanAnd(
                        new Node\Expr\Assign($valTemp, $rawValExpr),
                        new Node\Expr\ConstFetch(new Node\Name('false'))
                    );

                    $n->value = new Node\Expr\Ternary(
                        new Node\Expr\BinaryOp\BooleanOr(
                            $assignAndFalse,
                            self::buildInlineYieldCheckExpr($checkKeyExpr, clone $valTemp)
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
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkYield'),
                    [
                        new Node\Arg(new Node\Scalar\MagicConst\Method()),
                        new Node\Arg($checkKeyExpr),
                        new Node\Arg($valArgExpr),
                        new Node\Arg($thisArg),
                        new Node\Arg($scopeArg),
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
                    self::buildTypeErrorThrowExpr(new Node\Expr\Variable('__typephpYld'), $n->getStartLine()),
                    $yieldSuccessExpr
                );

                $n->value = $preEvalHoistedValue !== null
                    ? new Node\Expr\Ternary($preEvalHoistedValue[0], new Node\Expr\ConstFetch(new Node\Name('null')), $wrappedVal)
                    : $wrappedVal;
            }
        }

        if ($byRefParams !== []) {
            $valExpr = $n->value ?? new Node\Expr\ConstFetch(new Node\Name('null'));
            $n->value = self::buildParamOutGuardExpr($byRefParams, $valExpr, $thisArg, $n->getStartLine(), $needsReturnVars);
        }

        if (! $wrapSend) {
            return $n;
        }

        $sndVar = static fn (): Node\Expr\Variable => new Node\Expr\Variable('__typephpSnd');
        $checkSendCall = new Node\Expr\FuncCall(
            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkSend'),
            [
                new Node\Arg(new Node\Scalar\MagicConst\Method()),
                new Node\Arg($sndVar()),
                new Node\Arg($thisArg),
                new Node\Arg($scopeArg),
            ]
        );

        $slowSend = new Node\Expr\Ternary(
            new Node\Expr\Instanceof_(
                new Node\Expr\Assign($sndVar(), $checkSendCall),
                new Node\Name\FullyQualified('TypePHP\Internal\Diagnostic\ErrorMessage')
            ),
            self::buildTypeErrorThrowExpr($sndVar()),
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
     * Determines whether a Return_ node already wrapped by ContractVisitor::handleReturn()
     * safely subsumes the enclosing function/generator return contract.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
     */
    public static function inlineVarSubsumesReturn(
        Node\Stmt\Return_ $returnNode,
        ?TypeNode $targetReturnType,
        bool $isEliminationSafe,
        array $effectiveAliases = [],
        string $currentFile = '',
        ?string $currentNamespace = null
    ): bool {
        if ($returnNode->getAttribute('typephp_var_wrapped') !== true) {
            return false;
        }

        $varTypeString = $returnNode->getAttribute('typephp_var_type');
        if (! \is_string($varTypeString) || $varTypeString === '') {
            return true;
        }

        if (
            ! $isEliminationSafe
            || $targetReturnType === null
            || EliminationSafetyPolicy::containsObjectGeneric($targetReturnType)
            || ! Config::isInlineScalarsEnabled()
            || ! Config::isInlineArraysEnabled()
            || ! Config::isInlineObjectsEnabled()
            || ! Config::isInlineGenericsEnabled()
            || ! Config::isInlineCallablesEnabled()
        ) {
            return false;
        }

        try {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $tokens = new TokenIterator($lexer->tokenize(DocblockNormalizer::normalize($varTypeString)));
            $varTypeNode = $typeParser->parse($tokens);

            if ($effectiveAliases !== []) {
                $varTypeNode = DocblockParser::substituteAliases($varTypeNode, $effectiveAliases);
            }

            if ($currentFile !== '') {
                $varTypeNode = SpecialTypeResolver::resolveForFile($varTypeNode, $currentFile, $currentNamespace, false);
                $targetReturnType = SpecialTypeResolver::resolveForFile($targetReturnType, $currentFile, $currentNamespace, false);
            }

            if ($varTypeNode instanceof NullableTypeNode) {
                $varTypeNode = new UnionTypeNode([$varTypeNode->type, new IdentifierTypeNode('null')]);
            }

            if ($targetReturnType instanceof NullableTypeNode) {
                $targetReturnType = new UnionTypeNode([$targetReturnType->type, new IdentifierTypeNode('null')]);
            }

            return TemplateManager::checkVariance(
                $varTypeNode,
                $targetReturnType,
                GenericTypeNode::VARIANCE_COVARIANT
            );
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return false;
        }
    }

    /**
     * Returns the last meaningful (non-Nop) statement in a statement list, ignoring
     * trailing PhpParser Nop nodes emitted for trailing comments or empty semicolons.
     *
     * @param array<Node\Stmt> $stmts
     */
    public static function getLastEffectiveStatement(array $stmts): ?Node\Stmt
    {
        $last = null;
        foreach ($stmts as $stmt) {
            if (! ($stmt instanceof Node\Stmt\Nop)) {
                $last = $stmt;
            }
        }

        return $last;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool}|null $classContext
     * @param array<string> $byRefParams
     * @param array<string, TypeNode> $trustedParamTypes
     * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
     *
     * @return array<Node\Stmt>
     */
    private static function wrapGeneratorReturns(
        array $stmts,
        Node\Expr $thisArg,
        Node\Stmt\Function_|Node\Stmt\ClassMethod|null $functionNode = null,
        ?array $classContext = null,
        ?TypeNode $returnTypeNode = null,
        string $currentFile = '',
        bool $hasMethodTemplates = false,
        bool $needsReturnVars = false,
        array $byRefParams = [],
        bool $hasSelfOut = false,
        bool $hasScope = false,
        array $trustedParamTypes = [],
        bool $useDynamicMethodKey = false,
        ?string $currentNamespace = null,
        array $effectiveAliases = [],
        bool $isTrait = false
    ): array {
        $canEliminate = $functionNode !== null
            && ! $hasMethodTemplates
            && ! ($classContext['hasTemplates'] ?? false)
            && EliminationSafetyPolicy::isGeneratorEliminationSafe($functionNode, $classContext, $returnTypeNode);

        $genContract = ($canEliminate && $returnTypeNode !== null)
            ? GeneratorEvaluator::extractContract($returnTypeNode)
            : null;

        $explicitGenContract = ($returnTypeNode !== null && Config::isEliminateStaticallyProvenChecksEnabled())
            ? GeneratorEvaluator::extractContract($returnTypeNode)
            : null;

        $refTaintedVars = self::collectReferenceTaintedVariables($stmts, $functionNode !== null ? $functionNode->params : []);

        if ($genContract !== null) {
            self::tagPrecedingAssignments($stmts, $refTaintedVars);
        }

        $needsGenKeyTracker = self::needsGeneratorKeyTracker($stmts, $genContract ?? $explicitGenContract);

        $traverser = new NodeTraverser();
        $visitor = new class (
            $thisArg,
            $genContract,
            $explicitGenContract,
            $currentFile,
            $needsReturnVars,
            $byRefParams,
            $hasSelfOut,
            $trustedParamTypes,
            $useDynamicMethodKey,
            $currentNamespace,
            $effectiveAliases,
            $isTrait,
            $refTaintedVars,
            $needsGenKeyTracker
        ) extends NodeVisitorAbstract {
            public bool $usedHoistedYieldOp = false;

            public bool $usedWrapSend = false;

            private int $yieldKeyCounter = 0;

            /**
             * @param array{key: ?TypeNode, value: ?TypeNode, send: ?TypeNode, return: ?TypeNode}|null $genContract
             * @param array{key: ?TypeNode, value: ?TypeNode, send: ?TypeNode, return: ?TypeNode}|null $explicitGenContract
             * @param array<string> $byRefParams
             * @param array<string, TypeNode> $trustedParamTypes
             * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
             * @param array<string, true> $refTaintedVars
             */
            public function __construct(
                private Node\Expr $thisArg,
                private ?array $genContract,
                private ?array $explicitGenContract,
                private string $currentFile,
                private bool $needsReturnVars,
                private array $byRefParams,
                private bool $hasSelfOut,
                private array $trustedParamTypes,
                private bool $useDynamicMethodKey,
                private ?string $currentNamespace,
                private array $effectiveAliases,
                private bool $isTrait,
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

                    $useHoistedYieldOp = $wrapYield
                        && ! $this->needsGenKeyTracker
                        && Config::isEliminateStaticallyProvenChecksEnabled();
                    if ($useHoistedYieldOp) {
                        $this->usedHoistedYieldOp = true;
                    }
                    if ($wrapSend) {
                        $this->usedWrapSend = true;
                    }

                    return FunctionContractInjector::buildWrappedYieldNode(
                        $n,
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
                        $n->expr = new Node\Expr\FuncCall(
                            new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::wrapIterable'),
                            [
                                new Node\Arg(new Node\Scalar\MagicConst\Method()),
                                new Node\Arg(new Node\Scalar\String_('return')),
                                new Node\Arg($n->expr),
                                new Node\Arg($this->thisArg),
                            ]
                        );
                    }

                    if ($this->byRefParams !== []) {
                        $n->expr = FunctionContractInjector::buildParamOutGuardExpr(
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

                    $hasExitGuards = $this->hasSelfOut || $this->byRefParams !== [];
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
                                $this->trustedParamTypes,
                                $this->currentNamespace
                            ))
                            || ($this->explicitGenContract !== null && $this->explicitGenContract['return'] === null);
                    }

                    if ($skipGenReturnCheck) {
                        if (! $hasExitGuards) {
                            return $n;
                        }

                        if ($originalExpr === null) {
                            $exitStmts = [];
                            if ($this->hasSelfOut) {
                                $exitStmts[] = FunctionContractInjector::buildSelfOutCheckStmt($this->thisArg, $this->needsReturnVars, $this->useDynamicMethodKey, $this->isTrait);
                            }
                            if ($this->byRefParams !== []) {
                                $exitStmts = [...$exitStmts, ...FunctionContractInjector::buildParamOutCheckStmts($this->byRefParams, $this->thisArg, $this->needsReturnVars)];
                            }

                            return [...$exitStmts, $n];
                        }

                        $n->expr = FunctionContractInjector::wrapReturnExprWithExitGuards(
                            $originalExpr,
                            $valueExpr,
                            $needsHoist,
                            $this->hasSelfOut,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars,
                            $this->useDynamicMethodKey,
                            $this->isTrait
                        );

                        return $n;
                    }

                    $scopeArg = new Node\Expr\BinaryOp\Coalesce(
                        new Node\Expr\Variable('__typephpScope'),
                        new Node\Expr\ConstFetch(new Node\Name('null'))
                    );

                    $checkCall = new Node\Expr\FuncCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkGeneratorReturn'),
                        [
                            new Node\Arg(new Node\Scalar\MagicConst\Method()),
                            new Node\Arg($valueExpr),
                            new Node\Arg($this->thisArg),
                            new Node\Arg($scopeArg),
                        ]
                    );

                    $resultExpr = FunctionContractInjector::buildTernaryReturnExpr($checkCall, $n->getStartLine());

                    $n->expr = $hasExitGuards
                        ? FunctionContractInjector::wrapReturnExprWithExitGuards(
                            $originalExpr,
                            $resultExpr,
                            $needsHoist,
                            $this->hasSelfOut,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars,
                            $this->useDynamicMethodKey,
                            $this->isTrait
                        )
                        : $resultExpr;

                    return $n;
                }

                return null;
            }
        };
        $traverser->addVisitor($visitor);

        $yieldTrustInfo = ($thisArg instanceof Node\Expr\Variable && $thisArg->name === 'this')
            ? self::detectTrustedPropYieldSources($stmts)
            : null;

        /** @var ?Node\Stmt\Foreach_ $cleanGenForeach */
        $cleanGenForeach = null;
        if ($yieldTrustInfo !== null && $byRefParams === [] && ! $needsGenKeyTracker) {
            $origForeach = $stmts[$yieldTrustInfo['foreachIndex']] ?? null;
            if ($origForeach instanceof Node\Stmt\Foreach_ && self::hasNoTypephpCalls($origForeach)) {
                $cleanGenForeach = self::cloneForeachClean($origForeach);
            }
        }

        /** @var array<Node\Stmt> $newStmts */
        $newStmts = $traverser->traverse($stmts);

        if ($visitor->usedHoistedYieldOp) {
            $yieldOpArgs = [
                new Node\Arg(new Node\Scalar\MagicConst\Method()),
                new Node\Arg($thisArg),
                new Node\Arg(new Node\Expr\BinaryOp\Coalesce(
                    new Node\Expr\Variable('__typephpScope'),
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                )),
            ];

            if ($yieldTrustInfo !== null) {
                $hint = $yieldTrustInfo['hint'];
                $hintItems = [
                    new Node\ArrayItem($hint[0] !== null ? new Node\Scalar\String_($hint[0]) : new Node\Expr\ConstFetch(new Node\Name('null'))),
                    new Node\ArrayItem($hint[1] !== null ? new Node\Scalar\String_($hint[1]) : new Node\Expr\ConstFetch(new Node\Name('null'))),
                    new Node\ArrayItem($hint[2] !== null ? new Node\Scalar\String_($hint[2]) : new Node\Expr\ConstFetch(new Node\Name('null'))),
                ];

                if ($yieldTrustInfo['ctorClass'] !== null && $yieldTrustInfo['ctorArgs'] !== null) {
                    $ctorExpr = new Node\Expr\BinaryOp\Concat(
                        new Node\Scalar\String_('new:'),
                        new Node\Expr\BinaryOp\Concat(
                            new Node\Expr\ClassConstFetch(clone $yieldTrustInfo['ctorClass'], 'class'),
                            new Node\Scalar\String_(':' . $yieldTrustInfo['ctorArgs'])
                        )
                    );
                    $hintItems[] = new Node\ArrayItem($ctorExpr);
                } else {
                    $hintItems[] = new Node\ArrayItem($hint[3] !== null ? new Node\Scalar\String_($hint[3]) : new Node\Expr\ConstFetch(new Node\Name('null')));
                }

                $yieldOpArgs[] = new Node\Arg(new Node\Expr\Array_($hintItems));

                if ($cleanGenForeach !== null && $visitor->usedWrapSend) {
                    $yieldOpArgs[] = new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('true')));
                }
            }

            if ($cleanGenForeach !== null && $yieldTrustInfo !== null) {
                $targetIdx = $yieldTrustInfo['foreachIndex'];
                if (isset($newStmts[$targetIdx]) && $newStmts[$targetIdx] instanceof Node\Stmt\Foreach_) {
                    $fastIf = new Node\Stmt\If_(
                        new Node\Expr\BinaryOp\Identical(
                            new Node\Expr\Variable('__typephpYldOp'),
                            new Node\Scalar\LNumber(0)
                        ),
                        ['stmts' => [$cleanGenForeach, new Node\Stmt\Goto_('__typephpGFL0')]]
                    );
                    $fastIf->setAttribute('typephp_injected', true);

                    $labelStmt = new Node\Stmt\Label('__typephpGFL0');
                    $labelStmt->setAttribute('typephp_injected', true);

                    /** @var array<Node\Stmt> $spliced */
                    $spliced = [];
                    foreach ($newStmts as $idx => $s) {
                        if ($idx === $targetIdx) {
                            $spliced[] = $fastIf;
                            $spliced[] = $s;
                            $spliced[] = $labelStmt;
                        } else {
                            $spliced[] = $s;
                        }
                    }
                    $newStmts = $spliced;
                }
            }

            $yieldOpInitStmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('__typephpYldOp'),
                    new Node\Expr\StaticCall(
                        new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                        'getFastYieldOp',
                        $yieldOpArgs
                    )
                )
            );
            $yieldOpInitStmt->setAttribute('typephp_injected', true);
            $newStmts = [$yieldOpInitStmt, ...$newStmts];
        }

        if ($needsGenKeyTracker) {
            $genKeyInitStmt = new Node\Stmt\Expression(
                new Node\Expr\Assign(
                    new Node\Expr\Variable('__typephpGenKey'),
                    new Node\Scalar\LNumber(-1)
                )
            );
            $genKeyInitStmt->setAttribute('typephp_injected', true);
            $newStmts = [$genKeyInitStmt, ...$newStmts];
        }

        $lastStmt = self::getLastEffectiveStatement($newStmts);
        if (! $lastStmt instanceof Node\Stmt\Return_ && ! ($lastStmt instanceof Node\Stmt\Expression && $lastStmt->expr instanceof Node\Expr\Throw_)) {
            $exitStmts = [];
            if ($hasSelfOut) {
                $exitStmts[] = self::buildSelfOutCheckStmt($thisArg, $needsReturnVars, $useDynamicMethodKey, $isTrait);
            }

            $paramOutStmts = $byRefParams !== []
                ? self::buildParamOutCheckStmts($byRefParams, $thisArg, $needsReturnVars)
                : [];

            if ($paramOutStmts !== []) {
                $exitStmts = [...$exitStmts, ...$paramOutStmts];
            }

            if ($exitStmts !== []) {
                $newStmts = [...$newStmts, ...$exitStmts];
            }

            $canSkipImplicitGenReturn = ($genContract !== null
                && GeneratorEvaluator::canEliminateGeneratorReturn(null, $genContract['return'], $currentFile, $trustedParamTypes, $currentNamespace))
                || ($explicitGenContract !== null && $explicitGenContract['return'] === null);

            if (! $canSkipImplicitGenReturn) {
                $scopeArg = new Node\Expr\BinaryOp\Coalesce(
                    new Node\Expr\Variable('__typephpScope'),
                    new Node\Expr\ConstFetch(new Node\Name('null'))
                );

                $checkCall = new Node\Expr\FuncCall(
                    new Node\Name\FullyQualified('TypePHP\Internal\RuntimeTypeChecker::checkGeneratorReturn'),
                    [
                        new Node\Arg(new Node\Scalar\MagicConst\Method()),
                        new Node\Arg(new Node\Expr\ConstFetch(new Node\Name('null'))),
                        new Node\Arg($thisArg),
                        new Node\Arg($scopeArg),
                    ]
                );

                $fallbackLine = $lastStmt instanceof Node\Stmt ? $lastStmt->getStartLine() : null;
                $ternaryExpr = self::buildTernaryReturnExpr($checkCall, $fallbackLine);

                $retStmt = new Node\Stmt\Return_($ternaryExpr);
                $retStmt->setAttribute('typephp_injected', true);
                $retStmt->setAttribute('typephp_generator_return_wrapped', true);
                $newStmts[] = $retStmt;
            }
        }

        return $newStmts;
    }

    /**
     * Checks that a Foreach_ subtree contains no injected TypePHP runtime calls before cloning it for a fast loop.
     */
    private static function hasNoTypephpCalls(Node\Stmt\Foreach_ $loop): bool
    {
        $visitor = new class () extends NodeVisitorAbstract {
            public bool $hasTypephp = false;

            public function enterNode(Node $n): ?int
            {
                if ($this->hasTypephp) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Expr\FuncCall && $n->name instanceof Node\Name) {
                    if (str_starts_with(ltrim($n->name->toString(), '\\'), 'TypePHP\\')) {
                        $this->hasTypephp = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                } elseif (($n instanceof Node\Expr\StaticCall || $n instanceof Node\Expr\New_) && $n->class instanceof Node\Name) {
                    if (str_starts_with(ltrim($n->class->toString(), '\\'), 'TypePHP\\')) {
                        $this->hasTypephp = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse([$loop]);

        return ! $visitor->hasTypephp;
    }

    /**
     * Deep-clones a Foreach_ statement and clears AST attributes/comments for clean single-line fast-loop emission.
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
     * Detects simple property-backed generator bodies consisting solely of optional snapshot assignments
     * (`$snap = $this->prop`) followed by a single `foreach ($this->propA as [$idx =>] $val) { yield ...; }`
     * so `getFastYieldOp()` can safely elide redundant yield checks against validated array properties
     * or trusted iterable-backed constructor yields.
     *
     * @param array<Node\Stmt> $stmts
     *
     * @return ?array{
     *     hint: array{0: ?string, 1: ?string, 2: ?string, 3: ?string},
     *     ctorClass: ?Node\Name,
     *     ctorArgs: ?string,
     *     foreachIndex: int|string
     * }
     */
    private static function detectTrustedPropYieldSources(array $stmts): ?array
    {
        /** @var array<string, string> $snapshots localVar => propName */
        $snapshots = [];
        /** @var ?Node\Stmt\Foreach_ $foreach */
        $foreach = null;
        /** @var int|string|null $foreachIndex */
        $foreachIndex = null;

        foreach ($stmts as $stmtIdx => $stmt) {
            if ($stmt instanceof Node\Stmt\Nop) {
                continue;
            }

            if ($foreach !== null) {
                return null;
            }

            if (
                $stmt instanceof Node\Stmt\Expression
                && $stmt->expr instanceof Node\Expr\Assign
                && $stmt->expr->var instanceof Node\Expr\Variable
                && \is_string($stmt->expr->var->name)
                && ! isset($snapshots[$stmt->expr->var->name])
                && $stmt->expr->expr instanceof Node\Expr\PropertyFetch
                && $stmt->expr->expr->var instanceof Node\Expr\Variable
                && $stmt->expr->expr->var->name === 'this'
                && $stmt->expr->expr->name instanceof Node\Identifier
            ) {
                $snapshots[$stmt->expr->var->name] = $stmt->expr->expr->name->toString();

                continue;
            }

            if ($stmt instanceof Node\Stmt\Foreach_) {
                $foreach = $stmt;
                $foreachIndex = $stmtIdx;

                continue;
            }

            return null;
        }

        if ($foreach === null || $foreachIndex === null || $foreach->byRef) {
            return null;
        }

        $iterProp = null;
        if (
            $foreach->expr instanceof Node\Expr\PropertyFetch
            && $foreach->expr->var instanceof Node\Expr\Variable
            && $foreach->expr->var->name === 'this'
            && $foreach->expr->name instanceof Node\Identifier
        ) {
            $iterProp = $foreach->expr->name->toString();
        } elseif (
            $foreach->expr instanceof Node\Expr\Variable
            && \is_string($foreach->expr->name)
            && isset($snapshots[$foreach->expr->name])
        ) {
            $iterProp = $snapshots[$foreach->expr->name];
        }

        if ($iterProp === null) {
            return null;
        }

        if (! ($foreach->valueVar instanceof Node\Expr\Variable) || ! \is_string($foreach->valueVar->name)) {
            return null;
        }
        $valVar = $foreach->valueVar->name;

        $idxVar = null;
        if ($foreach->keyVar !== null) {
            if (! ($foreach->keyVar instanceof Node\Expr\Variable) || ! \is_string($foreach->keyVar->name)) {
                return null;
            }
            $idxVar = $foreach->keyVar->name;
        }

        /** @var ?Node\Expr\Yield_ $yieldExpr */
        $yieldExpr = null;
        foreach ($foreach->stmts as $loopStmt) {
            if ($loopStmt instanceof Node\Stmt\Nop) {
                continue;
            }
            if ($yieldExpr === null && $loopStmt instanceof Node\Stmt\Expression && $loopStmt->expr instanceof Node\Expr\Yield_) {
                $yieldExpr = $loopStmt->expr;

                continue;
            }

            return null;
        }

        if ($yieldExpr === null || $yieldExpr->value === null) {
            return null;
        }

        $keyProp = null;
        $keyPart = null;
        if ($yieldExpr->key === null) {
            $keyPart = 'non-neg-int';
        } elseif ($yieldExpr->key instanceof Node\Expr\Variable && \is_string($yieldExpr->key->name)) {
            if ($yieldExpr->key->name === $valVar) {
                $keyProp = $iterProp;
                $keyPart = 'val';
            } elseif ($idxVar !== null && $yieldExpr->key->name === $idxVar) {
                $keyProp = $iterProp;
                $keyPart = 'key';
            }
        }

        $valProp = null;
        $valPart = null;
        /** @var ?Node\Name $ctorClass */
        $ctorClass = null;
        /** @var ?string $ctorArgs */
        $ctorArgs = null;

        if ($yieldExpr->value instanceof Node\Expr\Variable && \is_string($yieldExpr->value->name)) {
            if ($yieldExpr->value->name === $valVar) {
                $valProp = $iterProp;
                $valPart = 'val';
            } elseif ($idxVar !== null && $yieldExpr->value->name === $idxVar) {
                $valProp = $iterProp;
                $valPart = 'key';
            }
        } elseif (
            $idxVar !== null
            && $yieldExpr->value instanceof Node\Expr\ArrayDimFetch
            && $yieldExpr->value->dim instanceof Node\Expr\Variable
            && $yieldExpr->value->dim->name === $idxVar
        ) {
            if (
                $yieldExpr->value->var instanceof Node\Expr\PropertyFetch
                && $yieldExpr->value->var->var instanceof Node\Expr\Variable
                && $yieldExpr->value->var->var->name === 'this'
                && $yieldExpr->value->var->name instanceof Node\Identifier
            ) {
                $valProp = $yieldExpr->value->var->name->toString();
                $valPart = 'val';
            } elseif (
                $yieldExpr->value->var instanceof Node\Expr\Variable
                && \is_string($yieldExpr->value->var->name)
                && $yieldExpr->value->var->name !== $valVar
                && $yieldExpr->value->var->name !== $idxVar
                && isset($snapshots[$yieldExpr->value->var->name])
            ) {
                $valProp = $snapshots[$yieldExpr->value->var->name];
                $valPart = 'val';
            }
        } elseif (
            $yieldExpr->value instanceof Node\Expr\New_
            && $yieldExpr->value->class instanceof Node\Name
            && ! \in_array(strtolower($yieldExpr->value->class->toString()), ['static', 'parent'], true)
            && ! $yieldExpr->value->isFirstClassCallable()
        ) {
            /** @var list<string> $argParts */
            $argParts = [];
            $allArgsOk = true;
            foreach ($yieldExpr->value->getArgs() as $arg) {
                if ($arg->unpack || $arg->name !== null || $arg->byRef) {
                    $allArgsOk = false;

                    break;
                }
                if (! ($arg->value instanceof Node\Expr\Variable) || ! \is_string($arg->value->name)) {
                    $allArgsOk = false;

                    break;
                }
                if ($arg->value->name === $valVar) {
                    $argParts[] = 'val';
                } elseif ($idxVar !== null && $arg->value->name === $idxVar) {
                    $argParts[] = 'key';
                } else {
                    $allArgsOk = false;

                    break;
                }
            }

            if ($allArgsOk && $argParts !== []) {
                $valProp = $iterProp;
                $ctorClass = $yieldExpr->value->class;
                $ctorArgs = implode(',', $argParts);
            }
        }

        if ($keyPart === null && $valPart === null && $ctorClass === null) {
            return null;
        }

        return [
            'hint' => [$keyProp, $keyPart, $valProp, $valPart],
            'ctorClass' => $ctorClass,
            'ctorArgs' => $ctorArgs,
            'foreachIndex' => $foreachIndex,
        ];
    }

    /**
     * Detects method bodies consisting solely of a single `foreach ($this->prop as [$k =>] $v)`
     * where `$paramName` is only ever directly invoked with `$v`/`$k` loop variables and no mutations
     * or escaping uses occur, allowing `wrapCallable()` to unwrap proven-safe unconstrained callbacks.
     *
     * @param array<Node\Stmt> $stmts
     *
     * @return ?array{0: string, 1: list<'key'|'val'>}
     */
    private static function detectTrustedCallbackLoopSource(string $paramName, array $stmts): ?array
    {
        /** @var ?Node\Stmt\Foreach_ $foreach */
        $foreach = null;
        foreach ($stmts as $stmt) {
            if ($stmt instanceof Node\Stmt\Nop) {
                continue;
            }
            if ($foreach === null && $stmt instanceof Node\Stmt\Foreach_) {
                $foreach = $stmt;

                continue;
            }

            return null;
        }

        if ($foreach === null || $foreach->byRef) {
            return null;
        }

        if (
            ! ($foreach->expr instanceof Node\Expr\PropertyFetch)
            || ! ($foreach->expr->var instanceof Node\Expr\Variable)
            || $foreach->expr->var->name !== 'this'
            || ! ($foreach->expr->name instanceof Node\Identifier)
        ) {
            return null;
        }

        $propName = $foreach->expr->name->toString();

        if (! ($foreach->valueVar instanceof Node\Expr\Variable) || ! \is_string($foreach->valueVar->name)) {
            return null;
        }
        $valVar = $foreach->valueVar->name;

        $keyVar = null;
        if ($foreach->keyVar !== null) {
            if (! ($foreach->keyVar instanceof Node\Expr\Variable) || ! \is_string($foreach->keyVar->name)) {
                return null;
            }
            $keyVar = $foreach->keyVar->name;
        }

        if ($valVar === $paramName || $keyVar === $paramName) {
            return null;
        }

        $visitor = new class ($paramName, $valVar, $keyVar, $propName) extends NodeVisitorAbstract {
            public bool $disqualified = false;

            /**
             * @var ?list<'key'|'val'>
             */
            public ?array $callPattern = null;

            /**
             * @var \SplObjectStorage<Node\Expr\Variable, true>
             */
            private \SplObjectStorage $allowedCalleeVars;

            public function __construct(
                private string $paramName,
                private string $valVar,
                private ?string $keyVar,
                private string $propName
            ) {
                /** @var \SplObjectStorage<Node\Expr\Variable, true> $storage */
                $storage = new \SplObjectStorage();
                $this->allowedCalleeVars = $storage;
            }

            public function enterNode(Node $n): ?int
            {
                if ($this->disqualified) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if (
                    $n instanceof Node\Expr\Closure
                    || $n instanceof Node\Expr\ArrowFunction
                    || $n instanceof Node\Stmt\Function_
                    || $n instanceof Node\Stmt\ClassMethod
                    || $n instanceof Node\Stmt\Class_
                    || $n instanceof Node\Expr\Eval_
                    || $n instanceof Node\Expr\Include_
                    || $n instanceof Node\Stmt\Global_
                    || $n instanceof Node\Stmt\Static_
                    || $n instanceof Node\Stmt\Foreach_
                ) {
                    $this->disqualified = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if (
                    $n instanceof Node\Expr\Assign
                    || $n instanceof Node\Expr\AssignOp
                    || $n instanceof Node\Expr\AssignRef
                    || $n instanceof Node\Expr\PreInc
                    || $n instanceof Node\Expr\PostInc
                    || $n instanceof Node\Expr\PreDec
                    || $n instanceof Node\Expr\PostDec
                ) {
                    if ($this->targetsTracked($n->var)) {
                        $this->disqualified = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                    if ($n instanceof Node\Expr\AssignRef && $this->targetsTracked($n->expr)) {
                        $this->disqualified = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                } elseif ($n instanceof Node\Stmt\Unset_) {
                    foreach ($n->vars as $uVar) {
                        if ($this->targetsTracked($uVar)) {
                            $this->disqualified = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }
                    }
                } elseif ($n instanceof Node\Expr\FuncCall) {
                    if ($n->name instanceof Node\Expr\Variable && $n->name->name === $this->paramName) {
                        if ($n->isFirstClassCallable()) {
                            $this->disqualified = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }

                        /** @var list<'key'|'val'> $pattern */
                        $pattern = [];
                        foreach ($n->getArgs() as $arg) {
                            if ($arg->unpack || $arg->name !== null || $arg->byRef) {
                                $this->disqualified = true;

                                return NodeTraverser::STOP_TRAVERSAL;
                            }

                            if (! ($arg->value instanceof Node\Expr\Variable) || ! \is_string($arg->value->name)) {
                                $this->disqualified = true;

                                return NodeTraverser::STOP_TRAVERSAL;
                            }

                            if ($arg->value->name === $this->valVar) {
                                $pattern[] = 'val';
                            } elseif ($this->keyVar !== null && $arg->value->name === $this->keyVar) {
                                $pattern[] = 'key';
                            } else {
                                $this->disqualified = true;

                                return NodeTraverser::STOP_TRAVERSAL;
                            }
                        }

                        if ($pattern === [] || ($this->callPattern !== null && $this->callPattern !== $pattern)) {
                            $this->disqualified = true;

                            return NodeTraverser::STOP_TRAVERSAL;
                        }

                        $this->callPattern = $pattern;
                        $this->allowedCalleeVars[$n->name] = true;

                        return null;
                    }

                    if (! $n->isFirstClassCallable()) {
                        foreach ($n->getArgs() as $arg) {
                            if ($arg->value instanceof Node\Expr\Variable && \is_string($arg->value->name)) {
                                if ($arg->value->name === $this->valVar || ($this->keyVar !== null && $arg->value->name === $this->keyVar)) {
                                    $this->disqualified = true;

                                    return NodeTraverser::STOP_TRAVERSAL;
                                }
                            }
                        }
                    }
                } elseif ($n instanceof Node\Expr\Variable && $n->name === $this->paramName) {
                    if (! isset($this->allowedCalleeVars[$n])) {
                        $this->disqualified = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }
                } elseif ($n instanceof Node\Expr\CallLike) {
                    if (
                        ($n instanceof Node\Expr\MethodCall || $n instanceof Node\Expr\NullsafeMethodCall)
                        && $n->var instanceof Node\Expr\Variable
                        && $n->var->name === 'this'
                    ) {
                        $this->disqualified = true;

                        return NodeTraverser::STOP_TRAVERSAL;
                    }

                    if (! $n->isFirstClassCallable()) {
                        foreach ($n->getArgs() as $arg) {
                            if ($arg->value instanceof Node\Expr\Variable && \is_string($arg->value->name)) {
                                if ($arg->value->name === $this->valVar || ($this->keyVar !== null && $arg->value->name === $this->keyVar)) {
                                    $this->disqualified = true;

                                    return NodeTraverser::STOP_TRAVERSAL;
                                }
                            }
                        }
                    }
                }

                return null;
            }

            private function targetsTracked(Node\Expr $expr): bool
            {
                while ($expr instanceof Node\Expr\ArrayDimFetch) {
                    $expr = $expr->var;
                }

                if ($expr instanceof Node\Expr\Variable) {
                    if (! \is_string($expr->name)) {
                        return true;
                    }

                    return $expr->name === $this->paramName
                        || $expr->name === $this->valVar
                        || ($this->keyVar !== null && $expr->name === $this->keyVar)
                        || $expr->name === 'this';
                }

                if (
                    $expr instanceof Node\Expr\PropertyFetch
                    && $expr->var instanceof Node\Expr\Variable
                    && $expr->var->name === 'this'
                    && $expr->name instanceof Node\Identifier
                    && $expr->name->toString() === $this->propName
                ) {
                    return true;
                }

                return false;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($foreach->stmts);

        if ($visitor->disqualified || $visitor->callPattern === null) {
            return null;
        }

        return [$propName, $visitor->callPattern];
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string> $byRefParams
     * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool}|null $classContext
     * @param array<string, TypeNode> $trustedParamTypes
     * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
     * @param ?list<string> $lazySelfOutParamNames
     *
     * @return array<Node\Stmt>
     */
    private static function wrapNonGeneratorReturns(
        array $stmts,
        Node\Expr $thisArg,
        bool $isNativeVoid,
        bool $needsReturnVars = false,
        bool $hasReturn = true,
        array $byRefParams = [],
        bool $hasSelfOut = false,
        bool $isByRefReturn = false,
        Node\Stmt\Function_|Node\Stmt\ClassMethod|null $functionNode = null,
        ?array $classContext = null,
        ?TypeNode $returnTypeNode = null,
        string $currentFile = '',
        array $trustedParamTypes = [],
        bool $useDynamicMethodKey = false,
        bool $canGuardReturnCache = true,
        ?string $currentNamespace = null,
        array $effectiveAliases = [],
        bool $isMagicGet = false,
        bool $isTrait = false,
        ?array $lazySelfOutParamNames = null
    ): array {
        $refTaintedVars = self::collectReferenceTaintedVariables($stmts, $functionNode !== null ? $functionNode->params : []);
        self::tagPrecedingAssignments($stmts, $refTaintedVars);

        $traverser = new NodeTraverser();
        $traverser->addVisitor(new class (
            $thisArg,
            $isNativeVoid,
            $needsReturnVars,
            $hasReturn,
            $byRefParams,
            $hasSelfOut,
            $isByRefReturn,
            $functionNode,
            $classContext,
            $returnTypeNode,
            $currentFile,
            $trustedParamTypes,
            $useDynamicMethodKey,
            $canGuardReturnCache,
            $currentNamespace,
            $effectiveAliases,
            $isMagicGet,
            $isTrait,
            $refTaintedVars,
            $lazySelfOutParamNames
        ) extends NodeVisitorAbstract {
            /**
             * @param array<string> $byRefParams
             * @param array{name?: ?string, hasInheritance?: bool, hasRealInheritance?: bool, hasPropertyWithDoc?: bool, isReadonly?: bool, isFinal?: bool, hasTemplates?: bool}|null $classContext
             * @param array<string, TypeNode> $trustedParamTypes
             * @param array<string, TypeNode|GenericTypeAlias> $effectiveAliases
             * @param array<string, true> $refTaintedVars
             * @param ?list<string> $lazySelfOutParamNames
             */
            public function __construct(
                private Node\Expr $thisArg,
                private bool $isNativeVoid,
                private bool $needsReturnVars,
                private bool $hasReturn,
                private array $byRefParams,
                private bool $hasSelfOut,
                private bool $isByRefReturn,
                private Node\Stmt\Function_|Node\Stmt\ClassMethod|null $functionNode,
                private ?array $classContext,
                private ?TypeNode $returnTypeNode,
                private string $currentFile,
                private array $trustedParamTypes,
                private bool $useDynamicMethodKey,
                private bool $canGuardReturnCache,
                private ?string $currentNamespace,
                private array $effectiveAliases,
                private bool $isMagicGet,
                private bool $isTrait,
                private array $refTaintedVars,
                private ?array $lazySelfOutParamNames = null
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
                    $hasExitGuards = $this->hasSelfOut || $this->byRefParams !== [];

                    if ($this->isNativeVoid || $this->isByRefReturn || ($n->expr === null && ! $this->hasReturn)) {
                        $exitStmts = [];
                        if ($this->hasSelfOut) {
                            $exitStmts[] = FunctionContractInjector::buildSelfOutCheckStmt($this->thisArg, $this->needsReturnVars, $this->useDynamicMethodKey, $this->isTrait, $this->lazySelfOutParamNames);
                        }
                        if ($this->byRefParams !== []) {
                            $exitStmts = [...$exitStmts, ...FunctionContractInjector::buildParamOutCheckStmts($this->byRefParams, $this->thisArg, $this->needsReturnVars)];
                        }

                        $preEvalStmts = ($exitStmts !== [] || ($this->isByRefReturn && $this->hasReturn))
                            ? FunctionContractInjector::hoistReturnExprForExitChecks($n, $this->isByRefReturn)
                            : [];

                        if (! $this->hasReturn) {
                            return $exitStmts !== [] ? [...$preEvalStmts, ...$exitStmts, $n] : null;
                        }

                        $exprToWrap = $n->expr ?? new Node\Expr\ConstFetch(new Node\Name('null'));
                        $checkCall = FunctionContractInjector::buildReturnCheckCall($exprToWrap, $this->thisArg, $this->needsReturnVars);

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
                        $isReturnElimSafe = $this->functionNode !== null
                            && $this->returnTypeNode !== null
                            && EliminationSafetyPolicy::isReturnEliminationSafe($this->functionNode, $this->classContext, $this->returnTypeNode);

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
                                $this->trustedParamTypes,
                                $this->currentNamespace
                            );
                        }
                    }

                    if ($skipReturnCheck) {
                        if (! $hasExitGuards) {
                            return null;
                        }

                        $n->expr = FunctionContractInjector::wrapReturnExprWithExitGuards(
                            $originalExpr,
                            $valueExpr,
                            $needsHoist,
                            $this->hasSelfOut,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars,
                            $this->useDynamicMethodKey,
                            $this->isTrait
                        );

                        return null;
                    }

                    if ($this->canGuardReturnCache) {
                        $resultExpr = FunctionContractInjector::buildGuardedTernaryReturnExpr(
                            $valueExpr,
                            $this->thisArg,
                            $this->needsReturnVars,
                            $this->useDynamicMethodKey,
                            $n->getStartLine(),
                            $this->isTrait
                        );
                    } else {
                        $checkCall = FunctionContractInjector::buildReturnCheckCall($valueExpr, $this->thisArg, $this->needsReturnVars);
                        $resultExpr = FunctionContractInjector::buildTernaryReturnExpr(
                            $checkCall,
                            $this->isMagicGet ? null : $n->getStartLine()
                        );
                    }

                    $n->expr = $hasExitGuards
                        ? FunctionContractInjector::wrapReturnExprWithExitGuards(
                            $originalExpr,
                            $resultExpr,
                            $needsHoist,
                            $this->hasSelfOut,
                            $this->byRefParams,
                            $this->thisArg,
                            $n->getStartLine(),
                            $this->needsReturnVars,
                            $this->useDynamicMethodKey,
                            $this->isTrait
                        )
                        : $resultExpr;

                    return null;
                }

                return null;
            }
        });

        /** @var array<Node\Stmt> $newStmts */
        $newStmts = $traverser->traverse($stmts);

        $lastStmt = self::getLastEffectiveStatement($newStmts);
        if (! $lastStmt instanceof Node\Stmt\Return_ && ! ($lastStmt instanceof Node\Stmt\Expression && $lastStmt->expr instanceof Node\Expr\Throw_)) {
            $exitStmts = [];
            if ($hasSelfOut) {
                $exitStmts[] = self::buildSelfOutCheckStmt($thisArg, $needsReturnVars, $useDynamicMethodKey, $isTrait, $lazySelfOutParamNames);
            }

            $paramOutStmts = $byRefParams !== []
                ? self::buildParamOutCheckStmts($byRefParams, $thisArg, $needsReturnVars)
                : [];

            if ($paramOutStmts !== []) {
                $exitStmts = [...$exitStmts, ...$paramOutStmts];
            }

            if (! $hasReturn) {
                if ($exitStmts !== []) {
                    $newStmts = [...$newStmts, ...$exitStmts];
                }
            } else {
                $checkCall = self::buildReturnCheckCall(new Node\Expr\ConstFetch(new Node\Name('null')), $thisArg, $needsReturnVars);

                if ($isNativeVoid) {
                    $newStmts = [...$newStmts, ...$exitStmts, ...self::buildVoidReturnGuard($checkCall)];
                } elseif ($isByRefReturn) {
                    $fallbackLine = $lastStmt instanceof Node\Stmt ? $lastStmt->getStartLine() : null;
                    $retStmt = new Node\Stmt\Return_(null);
                    $retStmt->setAttribute('typephp_injected', true);
                    $byRefGuardStmts = self::buildByRefReturnGuard($checkCall, $retStmt, $fallbackLine);
                    $newStmts = [...$newStmts, ...$exitStmts, ...$byRefGuardStmts];
                } else {
                    $fallbackLine = (! $isMagicGet && $lastStmt instanceof Node\Stmt) ? $lastStmt->getStartLine() : null;
                    $ternaryExpr = $canGuardReturnCache
                        ? self::buildGuardedTernaryReturnExpr(
                            new Node\Expr\ConstFetch(new Node\Name('null')),
                            $thisArg,
                            $needsReturnVars,
                            $useDynamicMethodKey,
                            $fallbackLine,
                            $isTrait
                        )
                        : self::buildTernaryReturnExpr($checkCall, $fallbackLine);

                    $retStmt = new Node\Stmt\Return_($ternaryExpr);
                    $retStmt->setAttribute('typephp_injected', true);
                    $newStmts = [...$newStmts, ...$exitStmts, $retStmt];
                }
            }
        }

        return $newStmts;
    }

    /**
     * Collects variable names within the current function/closure scope that may be bound by reference
     * (by-ref parameters, by-ref closure uses, AssignRef targets, by-ref foreach value vars, or globals).
     *
     * @param array<Node\Stmt> $stmts
     * @param array<Node\Param> $params
     * @param array<Node\ClosureUse> $closureUses
     *
     * @return array<string, true>
     */
    public static function collectReferenceTaintedVariables(
        array $stmts,
        array $params = [],
        array $closureUses = []
    ): array {
        /** @var array<string, true> $tainted */
        $tainted = [];

        foreach ($params as $param) {
            if ($param->byRef && $param->var instanceof Node\Expr\Variable && \is_string($param->var->name)) {
                $tainted[$param->var->name] = true;
            }
        }

        foreach ($closureUses as $use) {
            if ($use->byRef && \is_string($use->var->name)) {
                $tainted[$use->var->name] = true;
            }
        }

        $visitor = new class ($tainted) extends NodeVisitorAbstract {
            /**
             * @param array<string, true> $tainted
             */
            public function __construct(public array &$tainted)
            {
            }

            public function enterNode(Node $n): ?int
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

                if ($n instanceof Node\Expr\AssignRef) {
                    $this->markVar($n->var);
                    $this->markVar($n->expr);
                } elseif ($n instanceof Node\Stmt\Foreach_ && $n->byRef) {
                    $this->markVar($n->valueVar);
                } elseif ($n instanceof Node\Stmt\Global_) {
                    foreach ($n->vars as $gv) {
                        $this->markVar($gv);
                    }
                } elseif ($n instanceof Node\ArrayItem && $n->byRef) {
                    $this->markVar($n->value);
                }

                return null;
            }

            private function markVar(Node $target): void
            {
                if ($target instanceof Node\Expr\Variable && \is_string($target->name)) {
                    $this->tainted[$target->name] = true;
                } elseif ($target instanceof Node\Expr\Array_ || $target instanceof Node\Expr\List_) {
                    foreach ($target->items as $item) {
                        if ($item !== null) {
                            $this->markVar($item->value);
                        }
                    }
                }
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $tainted;
    }

    /**
     * @param array<Node\Stmt> $stmts
     * @param array<string, true> $refTaintedVars
     */
    public static function tagPrecedingAssignments(array $stmts, array $refTaintedVars = []): void
    {
        $count = \count($stmts);
        for ($i = 1; $i < $count; $i++) {
            $curr = $stmts[$i];
            $prev = $stmts[$i - 1];

            if (
                ! ($prev instanceof Node\Stmt\Expression)
                || ! ($prev->expr instanceof Node\Expr\Assign)
                || ! ($prev->expr->var instanceof Node\Expr\Variable)
                || ! \is_string($prev->expr->var->name)
            ) {
                continue;
            }

            $assignedVarName = $prev->expr->var->name;
            if (isset($refTaintedVars[$assignedVarName])) {
                continue;
            }

            if (
                $curr instanceof Node\Stmt\Return_
                && $curr->expr instanceof Node\Expr\Variable
                && $curr->expr->name === $assignedVarName
            ) {
                $curr->setAttribute('typephp_preceding_assign_expr', $prev->expr->expr);
            } elseif (
                $curr instanceof Node\Stmt\Expression
                && $curr->expr instanceof Node\Expr\Yield_
                && $curr->expr->value instanceof Node\Expr\Variable
                && $curr->expr->value->name === $assignedVarName
                && ($curr->expr->key === null || ! self::exprMayMutateVar($curr->expr->key))
            ) {
                $curr->expr->setAttribute('typephp_preceding_assign_expr', $prev->expr->expr);
            }
        }
    }

    /**
     * Determines whether a generator body needs runtime auto-increment key tracking ($__typephpGenKey).
     *
     * @param array<Node\Stmt> $stmts
     * @param array{key: ?TypeNode, value: ?TypeNode, send: ?TypeNode, return: ?TypeNode}|null $genContract
     */
    public static function needsGeneratorKeyTracker(array $stmts, ?array $genContract): bool
    {
        if ($genContract !== null && GeneratorEvaluator::isOmittedKeyStaticallySatisfied($genContract['key'])) {
            return false;
        }

        $visitor = new class () extends NodeVisitorAbstract {
            public bool $hasOmittedKeyYield = false;

            public function enterNode(Node $n): ?int
            {
                if ($this->hasOmittedKeyYield) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod || $n instanceof Node\Stmt\Class_) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\Yield_ && $n->key === null) {
                    $this->hasOmittedKeyYield = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse($stmts);

        return $visitor->hasOmittedKeyYield;
    }

    /**
     * Checks whether a yield value expression contains a nested Yield_ or YieldFrom node.
     */
    public static function exprContainsYield(?Node\Expr $expr): bool
    {
        if ($expr === null) {
            return false;
        }

        $visitor = new class () extends NodeVisitorAbstract {
            public bool $found = false;

            public function enterNode(Node $n): ?int
            {
                if ($this->found) {
                    return NodeTraverser::STOP_TRAVERSAL;
                }

                if ($n instanceof Node\Expr\Closure || $n instanceof Node\Expr\ArrowFunction || $n instanceof Node\Stmt\Function_ || $n instanceof Node\Stmt\ClassMethod || $n instanceof Node\Stmt\Class_) {
                    return NodeTraverser::DONT_TRAVERSE_CHILDREN;
                }

                if ($n instanceof Node\Expr\Yield_ || $n instanceof Node\Expr\YieldFrom) {
                    $this->found = true;

                    return NodeTraverser::STOP_TRAVERSAL;
                }

                return null;
            }
        };

        $traverser = new NodeTraverser();
        $traverser->addVisitor($visitor);
        $traverser->traverse([$expr]);

        return $visitor->found;
    }

    /**
     * Checks whether an expression contains any assignment, increment/decrement,
     * call, or other side-effecting node that could mutate local state or have side effects.
     */
    public static function exprMayMutateVar(Node\Expr $expr): bool
    {
        return (new \PhpParser\NodeFinder())->findFirst($expr, static function (Node $n): bool {
            return $n instanceof Node\Expr\Assign
                || $n instanceof Node\Expr\AssignOp
                || $n instanceof Node\Expr\AssignRef
                || $n instanceof Node\Expr\PreInc
                || $n instanceof Node\Expr\PostInc
                || $n instanceof Node\Expr\PreDec
                || $n instanceof Node\Expr\PostDec
                || $n instanceof Node\Expr\CallLike
                || $n instanceof Node\Expr\Yield_
                || $n instanceof Node\Expr\YieldFrom
                || $n instanceof Node\Expr\Eval_
                || $n instanceof Node\Expr\Include_;
        }) !== null;
    }
}
