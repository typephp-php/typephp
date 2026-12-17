<?php

declare(strict_types=1);

namespace TypePHP\Internal\Resolver;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeUnsealedTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeForParameterNode;
use PHPStan\PhpDocParser\Ast\Type\ConditionalTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TemplateDeclarationTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ThisTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Diagnostic\TypeFormatter;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\ClassNameValidator;

/**
 * Resolves special type identifiers (self, static, parent, FQCNs) against Reflection or file contexts.
 *
 * @internal
 */
final class SpecialTypeResolver
{
    /**
     * Fast lookup set for built-in PHP and PHPDoc type keywords.
     */
    private const BUILTIN_TYPE_KEYWORDS = [
        'int' => true,
        'integer' => true,
        'string' => true,
        'float' => true,
        'double' => true,
        'bool' => true,
        'boolean' => true,
        'array' => true,
        'list' => true,
        'object' => true,
        'callable' => true,
        'pure-callable' => true,
        'iterable' => true,
        'resource' => true,
        'null' => true,
        'true' => true,
        'false' => true,
        'mixed' => true,
        'scalar' => true,
        'void' => true,
        'self' => true,
        'static' => true,
        'parent' => true,
        '$this' => true,
        'static-closure' => true,
        'static-pure-closure' => true,
        'positive-int' => true,
        'negative-int' => true,
        'non-positive-int' => true,
        'non-negative-int' => true,
        'non-zero-int' => true,
        'unsigned-int' => true,
        'positive-float' => true,
        'negative-float' => true,
        'non-positive-float' => true,
        'non-negative-float' => true,
        'non-zero-float' => true,
        'finite-float' => true,
        'class-string' => true,
        'interface-string' => true,
        'trait-string' => true,
        'enum-string' => true,
        'callable-string' => true,
        'numeric-string' => true,
        'non-empty-string' => true,
        'lowercase-string' => true,
        'non-empty-lowercase-string' => true,
        'uppercase-string' => true,
        'non-empty-uppercase-string' => true,
        'array-key' => true,
        'literal-string' => true,
        'truthy-string' => true,
        'non-falsy-string' => true,
        'non-empty-array' => true,
        'non-empty-list' => true,
        'non-empty-array-list' => true,
        'key-of' => true,
        'value-of' => true,
        'int-mask' => true,
        'int-mask-of' => true,
        'class-string-map' => true,
        'new' => true,
        'number' => true,
        'numeric' => true,
        'truthy' => true,
        'falsy' => true,
        'falsey' => true,
        'min' => true,
        'max' => true,
        '*' => true,
        'never' => true,
        'never-return' => true,
        'never-returns' => true,
        'no-return' => true,
        'open-resource' => true,
        'closed-resource' => true,
    ];

    /**
     * Scalar aliases that are not reserved keywords in PHP and can be user class names.
     */
    private const OVERRIDABLE_SCALAR_ALIASES = [
        'integer' => true,
        'boolean' => true,
        'double' => true,
    ];

    /**
     * In-memory cache for Reflection instances per context string.
     *
     * @var array<string, \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod>
     */
    private static array $reflectionContextCache = [];

    /**
     * In-memory 2D cache for resolved FQCNs of non-file entities: [$contextKey][$name] => FQCN.
     *
     * @var array<string, array<string, string>>
     */
    private static array $fqcnCache = [];

    /**
     * In-memory 2D cache for file FQCN resolutions: [$file][$name] => FQCN.
     *
     * @var array<string, array<string, string>>
     */
    private static array $fileFqcnCache = [];

    /**
     * In-memory 2D cache for class constant values: [$fqcn][$constName] => mixed.
     *
     * @var array<string, array<string, mixed>>
     */
    private static array $classConstantCache = [];

    /**
     * In-memory cache of file import maps keyed by filename.
     *
     * @var array<string, array<string, string>>
     */
    private static array $fileUseImports = [];

    /**
     * In-memory cache of file namespaces keyed by filename.
     *
     * @var array<string, string>
     */
    private static array $fileNamespaces = [];

    /**
     * In-memory cache of class trait use statement docblocks keyed by class FQCN.
     *
     * @var array<string, array<int, string>>
     */
    private static array $classTraitUseDocs = [];

    /**
     * In-memory cache of anonymous class trait use statement docblocks keyed by file and start line.
     *
     * @var array<string, array<int, array<int, string>>>
     */
    private static array $anonymousTraitUseDocs = [];

    /**
     * In-memory cache of per-namespace use import maps keyed by filename and namespace name.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private static array $fileNamespaceUseImports = [];

    /**
     * In-memory cache of file `use function` import maps keyed by filename.
     *
     * @var array<string, array<string, string>>
     */
    private static array $fileFunctionImports = [];

    /**
     * In-memory cache of per-namespace `use function` import maps keyed by filename and namespace name.
     *
     * @var array<string, array<string, array<string, string>>>
     */
    private static array $fileNamespaceFunctionImports = [];

    /**
     * Cache of function/method line ranges per file for anonymous class enclosing-scope lookup.
     *
     * @var array<string, list<array{start: int, end: int, callable: string}>>
     */
    private static array $fileCallableRanges = [];

    /**
     * In-memory cache of namespace line ranges keyed by filename.
     *
     * @var array<string, list<array{start: int, end: int, ns: string}>>
     */
    private static array $fileNamespaceRanges = [];

    /**
     * Registered file/namespace/enclosing-class context for synthetic closure keys.
     *
     * @var array<string, array{file: string, namespace: string, enclosingClass: ?string}>
     */
    private static array $closureContexts = [];

    private const RESOLVED_ATTRIBUTE = 'typephp_resolved';

    public static function registerClosureContext(string $closureKey, string $file, string $namespace, ?string $enclosingClass): void
    {
        self::$closureContexts[$closureKey] = [
            'file' => str_replace('\\', '/', $file),
            'namespace' => $namespace,
            'enclosingClass' => ($enclosingClass !== null && $enclosingClass !== '') ? $enclosingClass : null,
        ];
    }

    /**
     * In-memory cache for symbol existence lookups (negative entries cached only after autoload=true).
     *
     * @var array<string, bool>
     */
    private static array $symbolExistsCache = [];

    /**
     * Resets reflection context and dynamic caches. Preserves static file imports.
     */
    public static function reset(): void
    {
        self::$reflectionContextCache = [];
        self::$fqcnCache = [];
        self::$fileFqcnCache = [];
        self::$classConstantCache = [];
        self::$classTraitUseDocs = [];
        self::$anonymousTraitUseDocs = [];
        self::$closureContexts = [];
        self::$fileCallableRanges = [];
        self::$symbolExistsCache = [];
    }

    /**
     * Validates strict object identity ($value === $thisObj) when the return type node specifies $this.
     */
    public static function checkThisIdentity(TypeNode $returnTypeNode, mixed $value, ?object $thisObj, string $function): ?ErrorMessage
    {
        $isThisType = ($returnTypeNode instanceof ThisTypeNode)
            || ($returnTypeNode instanceof IdentifierTypeNode && strtolower($returnTypeNode->name) === '$this');

        if ($thisObj !== null && $isThisType && $value !== $thisObj) {
            return ErrorFactory::createError($function . '(): Return value must be $this instance, ' . TypeFormatter::formatGivenValue($value) . ' returned');
        }

        return null;
    }

    /**
     * Recursively resolves special type identifiers in a TypeNode AST using Reflection context.
     *
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     * @param array<string, true> $ignoredTemplates
     */
    public static function resolve(
        TypeNode $node,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj = null,
        array $ignoredTemplates = []
    ): TypeNode {
        if ($node instanceof IdentifierTypeNode) {
            if ($node->getAttribute(self::RESOLVED_ATTRIBUTE) === true || isset($ignoredTemplates[$node->name])) {
                return $node;
            }

            $lower = strtolower($node->name);
            if (isset(self::BUILTIN_TYPE_KEYWORDS[$lower]) && $lower !== 'self' && $lower !== 'parent' && $lower !== 'static' && $lower !== '$this') {
                if (! isset(self::OVERRIDABLE_SCALAR_ALIASES[$lower]) || $node->name === $lower) {
                    return $node;
                }
            }
        }

        if (\is_string($context) && isset(self::$closureContexts[$context])) {
            $closureCtx = self::$closureContexts[$context];
            if ($closureCtx['enclosingClass'] === null) {
                return $closureCtx['file'] !== ''
                    ? self::resolveForFile($node, $closureCtx['file'], $closureCtx['namespace'], true, $ignoredTemplates)
                    : $node;
            }
        }

        $ref = self::getReflectionContext($context);
        $declaringClass = $ref instanceof \ReflectionMethod
            ? $ref->getDeclaringClass()->getName()
            : ($ref instanceof \ReflectionClass ? $ref->getName() : null);

        return self::resolveWithContext($node, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveWithContext(
        TypeNode $node,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref,
        ?string $declaringClass,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj = null,
        array $ignoredTemplates = []
    ): TypeNode {
        if ($node instanceof InvalidGenericAliasBoundTypeNode) {
            return $node;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            $resolvedInner = self::resolveWithContext($node->inner, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);
            $resolvedConstraints = [];

            foreach ($node->constraints as $constraint) {
                $resolvedConstraints[] = [
                    'alias' => $constraint['alias'],
                    'template' => $constraint['template'],
                    'arg' => self::resolveWithContext($constraint['arg'], $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                    'bound' => self::resolveWithContext($constraint['bound'], $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                ];
            }

            return (new BoundedAliasTypeNode($resolvedInner, $resolvedConstraints))->evaluateConstraints();
        }

        if ($node instanceof IdentifierTypeNode) {
            if ($node->getAttribute(self::RESOLVED_ATTRIBUTE) === true || isset($ignoredTemplates[$node->name])) {
                return $node;
            }

            $lower = strtolower($node->name);
            if (isset(self::BUILTIN_TYPE_KEYWORDS[$lower]) && $lower !== 'self' && $lower !== 'parent' && $lower !== 'static' && $lower !== '$this') {
                if (! isset(self::OVERRIDABLE_SCALAR_ALIASES[$lower]) || $node->name === $lower) {
                    return $node;
                }
            }

            return self::resolveIdentifier($node, $declaringClass, $ref, $context, $thisObj);
        }

        if ($node instanceof ThisTypeNode) {
            if ($thisObj !== null) {
                return self::createResolvedIdentifier($thisObj::class);
            }

            if (\is_string($context)) {
                $callingClass = strstr($context, '::', true);
                if ($callingClass !== false && self::symbolExists($callingClass)) {
                    return self::createResolvedIdentifier($callingClass);
                }
            }

            return $node;
        }

        if ($node instanceof ConstTypeNode) {
            return self::resolveConstType($node, $declaringClass, $ref);
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            $resolvedBound = self::resolveWithContext($node->bound, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);

            return $resolvedBound === $node->bound
                ? $node
                : new TemplateDeclarationTypeNode($node->name, $resolvedBound);
        }

        if ($node instanceof GenericTypeNode) {
            $genericType = self::resolveWithContext($node->type, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);
            $changed = ($genericType !== $node->type);
            $isClassStringMap = $genericType instanceof IdentifierTypeNode
                && strtolower($genericType->name) === 'class-string-map';

            $argIgnored = $ignoredTemplates;
            $innerTypes = [];
            foreach ($node->genericTypes as $idx => $gt) {
                if ($idx === 0 && $gt instanceof TemplateDeclarationTypeNode) {
                    $resGt = self::resolveWithContext($gt, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);
                    $argIgnored[$gt->name] = true;
                } elseif ($idx === 0 && $isClassStringMap && $gt instanceof IdentifierTypeNode) {
                    $resGt = $gt;
                    $argIgnored[$gt->name] = true;
                } else {
                    $resGt = self::resolveWithContext($gt, $ref, $declaringClass, $context, $thisObj, $argIgnored);
                }

                if ($resGt !== $gt) {
                    $changed = true;
                }
                $innerTypes[] = $resGt;
            }

            if (! $changed) {
                return $node;
            }

            return new GenericTypeNode(
                $genericType instanceof IdentifierTypeNode ? $genericType : $node->type,
                $innerTypes,
                $node->variances
            );
        }

        if ($node instanceof OffsetAccessTypeNode) {
            return self::resolveOffsetAccess($node, $context, $thisObj, $ignoredTemplates);
        }

        if ($node instanceof ArrayShapeNode) {
            return self::resolveArrayShape($node, $context, $thisObj, $ignoredTemplates);
        }

        if ($node instanceof ObjectShapeNode) {
            return self::resolveObjectShape($node, $context, $thisObj, $ignoredTemplates);
        }

        if ($node instanceof CallableTypeNode) {
            return self::resolveCallable($node, $context, $thisObj, $ignoredTemplates);
        }

        if ($node instanceof ConditionalTypeNode) {
            return new ConditionalTypeNode(
                self::resolveWithContext($node->subjectType, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                self::resolveWithContext($node->targetType, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                self::resolveWithContext($node->if, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                self::resolveWithContext($node->else, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                $node->negated
            );
        }

        if ($node instanceof ConditionalTypeForParameterNode) {
            return new ConditionalTypeForParameterNode(
                $node->parameterName,
                self::resolveWithContext($node->targetType, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                self::resolveWithContext($node->if, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                self::resolveWithContext($node->else, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates),
                $node->negated
            );
        }

        if ($node instanceof NullableTypeNode) {
            $resInner = self::resolveWithContext($node->type, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);

            return $resInner === $node->type ? $node : new NullableTypeNode($resInner);
        }

        if ($node instanceof ArrayTypeNode) {
            $resInner = self::resolveWithContext($node->type, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);

            return $resInner === $node->type ? $node : new ArrayTypeNode($resInner);
        }

        if ($node instanceof UnionTypeNode) {
            $types = [];
            $changed = false;
            foreach ($node->types as $t) {
                $resT = self::resolveWithContext($t, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);
                if ($resT !== $t) {
                    $changed = true;
                }
                $types[] = $resT;
            }

            return $changed ? new UnionTypeNode($types) : $node;
        }

        if ($node instanceof IntersectionTypeNode) {
            $types = [];
            $changed = false;
            foreach ($node->types as $t) {
                $resT = self::resolveWithContext($t, $ref, $declaringClass, $context, $thisObj, $ignoredTemplates);
                if ($resT !== $t) {
                    $changed = true;
                }
                $types[] = $resT;
            }

            return $changed ? new IntersectionTypeNode($types) : $node;
        }

        return $node;
    }

    /**
     * Recursively resolves type identifiers in a TypeNode AST using file context (use imports and namespace).
     *
     * @param array<string, true> $ignoredTemplates
     */
    public static function resolveForFile(
        TypeNode $node,
        string $file,
        ?string $namespace = null,
        bool $autoload = true,
        array $ignoredTemplates = []
    ): TypeNode {
        $file = str_replace('\\', '/', $file);

        if ($node instanceof InvalidGenericAliasBoundTypeNode) {
            return clone $node;
        }

        if ($node instanceof BoundedAliasTypeNode) {
            $resolvedInner = self::resolveForFile($node->inner, $file, $namespace, $autoload, $ignoredTemplates);
            $resolvedConstraints = [];

            foreach ($node->constraints as $constraint) {
                $resolvedConstraints[] = [
                    'alias' => $constraint['alias'],
                    'template' => $constraint['template'],
                    'arg' => self::resolveForFile($constraint['arg'], $file, $namespace, $autoload, $ignoredTemplates),
                    'bound' => self::resolveForFile($constraint['bound'], $file, $namespace, $autoload, $ignoredTemplates),
                ];
            }

            $rebuilt = new BoundedAliasTypeNode($resolvedInner, $resolvedConstraints);

            return $autoload ? $rebuilt->evaluateConstraints() : $rebuilt;
        }

        if ($node instanceof ThisTypeNode) {
            return clone $node;
        }

        if ($node instanceof IdentifierTypeNode) {
            if ($node->getAttribute(self::RESOLVED_ATTRIBUTE) === true || isset($ignoredTemplates[$node->name])) {
                return clone $node;
            }

            $lower = strtolower($node->name);
            if (\in_array($lower, ['self', 'static', 'parent', '$this'], strict: true)) {
                return clone $node;
            }

            if (str_contains($node->name, '::')) {
                [$className, $member] = explode('::', $node->name, 2);
                $lowerClass = strtolower($className);
                if (\in_array($lowerClass, ['self', 'static', 'parent', '$this'], strict: true)) {
                    return clone $node;
                }

                $resolvedClass = self::resolveFqcnForFile($className, $file, $autoload, $namespace);

                if (
                    str_starts_with($className, '\\')
                    || $resolvedClass !== $className
                    || (! self::isBuiltInTypeKeyword($resolvedClass) && self::symbolExists($resolvedClass, $autoload))
                ) {
                    return self::createResolvedIdentifier($resolvedClass . '::' . $member);
                }

                return clone $node;
            }

            $fqcn = self::resolveFqcnForFile($node->name, $file, $autoload, $namespace);

            if (
                str_starts_with($node->name, '\\')
                || $fqcn !== $node->name
                || (! self::isBuiltInTypeKeyword($fqcn) && self::symbolExists($fqcn, $autoload))
            ) {
                return self::createResolvedIdentifier($fqcn);
            }

            return clone $node;
        }

        if ($node instanceof ConstTypeNode) {
            return self::resolveConstTypeForFile($node, $file, $namespace, $autoload);
        }

        if ($node instanceof TemplateDeclarationTypeNode) {
            $resolvedBound = self::resolveForFile($node->bound, $file, $namespace, $autoload, $ignoredTemplates);

            return $resolvedBound === $node->bound
                ? $node
                : new TemplateDeclarationTypeNode($node->name, $resolvedBound);
        }

        if ($node instanceof GenericTypeNode) {
            $genericType = self::resolveForFile($node->type, $file, $namespace, $autoload, $ignoredTemplates);
            $isClassStringMap = $genericType instanceof IdentifierTypeNode
                && strtolower($genericType->name) === 'class-string-map';

            $argIgnored = $ignoredTemplates;
            $innerTypes = [];
            foreach ($node->genericTypes as $idx => $gt) {
                if ($idx === 0 && $gt instanceof TemplateDeclarationTypeNode) {
                    $innerTypes[] = self::resolveForFile($gt, $file, $namespace, $autoload, $ignoredTemplates);
                    $argIgnored[$gt->name] = true;
                } elseif ($idx === 0 && $isClassStringMap && $gt instanceof IdentifierTypeNode) {
                    $innerTypes[] = $gt;
                    $argIgnored[$gt->name] = true;
                } else {
                    $innerTypes[] = self::resolveForFile($gt, $file, $namespace, $autoload, $argIgnored);
                }
            }

            return new GenericTypeNode(
                $genericType instanceof IdentifierTypeNode ? $genericType : $node->type,
                $innerTypes,
                $node->variances
            );
        }

        if ($node instanceof OffsetAccessTypeNode) {
            return self::resolveOffsetAccessForFile($node, $file, $namespace, $autoload, $ignoredTemplates);
        }

        if ($node instanceof ArrayShapeNode) {
            return self::resolveArrayShapeForFile($node, $file, $namespace, $autoload, $ignoredTemplates);
        }

        if ($node instanceof ObjectShapeNode) {
            return self::resolveObjectShapeForFile($node, $file, $namespace, $autoload, $ignoredTemplates);
        }

        if ($node instanceof CallableTypeNode) {
            return self::resolveCallableForFile($node, $file, $namespace, $autoload, $ignoredTemplates);
        }

        if ($node instanceof ConditionalTypeNode) {
            return new ConditionalTypeNode(
                self::resolveForFile($node->subjectType, $file, $namespace, $autoload, $ignoredTemplates),
                self::resolveForFile($node->targetType, $file, $namespace, $autoload, $ignoredTemplates),
                self::resolveForFile($node->if, $file, $namespace, $autoload, $ignoredTemplates),
                self::resolveForFile($node->else, $file, $namespace, $autoload, $ignoredTemplates),
                $node->negated
            );
        }

        if ($node instanceof ConditionalTypeForParameterNode) {
            return new ConditionalTypeForParameterNode(
                $node->parameterName,
                self::resolveForFile($node->targetType, $file, $namespace, $autoload, $ignoredTemplates),
                self::resolveForFile($node->if, $file, $namespace, $autoload, $ignoredTemplates),
                self::resolveForFile($node->else, $file, $namespace, $autoload, $ignoredTemplates),
                $node->negated
            );
        }

        if ($node instanceof NullableTypeNode) {
            return new NullableTypeNode(self::resolveForFile($node->type, $file, $namespace, $autoload, $ignoredTemplates));
        }

        if ($node instanceof ArrayTypeNode) {
            return new ArrayTypeNode(self::resolveForFile($node->type, $file, $namespace, $autoload, $ignoredTemplates));
        }

        if ($node instanceof UnionTypeNode) {
            $types = [];
            foreach ($node->types as $t) {
                $types[] = self::resolveForFile($t, $file, $namespace, $autoload, $ignoredTemplates);
            }

            return new UnionTypeNode($types);
        }

        if ($node instanceof IntersectionTypeNode) {
            $types = [];
            foreach ($node->types as $t) {
                $types[] = self::resolveForFile($t, $file, $namespace, $autoload, $ignoredTemplates);
            }

            return new IntersectionTypeNode($types);
        }

        return clone $node;
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     *
     * @return \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod
     */
    private static function getReflectionContext(\ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context): \ReflectionClass|\ReflectionFunction|\ReflectionMethod
    {
        if (\is_string($context)) {
            if (isset(self::$reflectionContextCache[$context])) {
                return self::$reflectionContextCache[$context];
            }

            if (isset(self::$closureContexts[$context])) {
                $enclosingClass = self::$closureContexts[$context]['enclosingClass'];
                if (
                    $enclosingClass !== null
                    && (class_exists($enclosingClass) || interface_exists($enclosingClass) || trait_exists($enclosingClass) || enum_exists($enclosingClass))
                ) {
                    /** @var class-string<object> $enclosingClass */
                    return self::$reflectionContextCache[$context] = new \ReflectionClass($enclosingClass);
                }
            }

            if (str_contains($context, '::')) {
                [$className, $methodName] = explode('::', $context, 2);

                if (class_exists($className) || interface_exists($className) || trait_exists($className) || enum_exists($className)) {
                    /** @var class-string<object> $className */
                    try {
                        return self::$reflectionContextCache[$context] = new \ReflectionMethod($className, $methodName);
                    } catch (\ReflectionException $e) {
                        DebugLog::swallowed($e); // @codeCoverageIgnore

                        return self::$reflectionContextCache[$context] = new \ReflectionClass($className);
                    }
                }

                /** @var class-string<object> $fallbackClass */
                $fallbackClass = \stdClass::class;

                return self::$reflectionContextCache[$context] = new \ReflectionClass($fallbackClass);
            }

            if (class_exists($context) || interface_exists($context) || trait_exists($context) || enum_exists($context)) {
                /** @var class-string<object> $context */
                return self::$reflectionContextCache[$context] = new \ReflectionClass($context);
            }

            try {
                return self::$reflectionContextCache[$context] = new \ReflectionFunction($context);
            } catch (\ReflectionException $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
                /** @var class-string<object> $fallbackClass */
                $fallbackClass = \stdClass::class;

                return self::$reflectionContextCache[$context] = new \ReflectionClass($fallbackClass);
            }
        }

        return $context;
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     */
    private static function resolveIdentifier(
        IdentifierTypeNode $node,
        ?string $declaringClass,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj = null
    ): IdentifierTypeNode {
        if ($node->getAttribute(self::RESOLVED_ATTRIBUTE) === true) {
            return $node;
        }

        $lower = strtolower($node->name);

        if ($lower === '$this') {
            if ($thisObj !== null) {
                return self::createResolvedIdentifier($thisObj::class);
            }

            if (\is_string($context)) {
                $callingClass = strstr($context, '::', true);
                if ($callingClass !== false && self::symbolExists($callingClass)) {
                    return self::createResolvedIdentifier($callingClass);
                }
            }

            return $node;
        }

        if ($lower === 'static') {
            if ($thisObj !== null) {
                return self::createResolvedIdentifier($thisObj::class);
            }

            if (\is_string($context)) {
                $callingClass = strstr($context, '::', true);
                if ($callingClass !== false && self::symbolExists($callingClass)) {
                    return self::createResolvedIdentifier($callingClass);
                }
            }

            return $node;
        }

        if ($lower === 'self' && $declaringClass !== null) {
            return self::createResolvedIdentifier($declaringClass);
        }

        if ($lower === 'parent' && $declaringClass !== null) {
            $parentClass = get_parent_class($declaringClass);
            if ($parentClass !== false) {
                return self::createResolvedIdentifier($parentClass);
            }
        }

        if (str_starts_with($lower, 'self::') && $declaringClass !== null) {
            return self::createResolvedIdentifier($declaringClass . substr($node->name, 4));
        }

        if (str_starts_with($lower, 'parent::') && $declaringClass !== null) {
            $parentClass = get_parent_class($declaringClass);
            if ($parentClass !== false) {
                return self::createResolvedIdentifier($parentClass . substr($node->name, 6));
            }
        }

        if (str_contains($node->name, '::')) {
            [$className, $member] = explode('::', $node->name, 2);
            $lowerClass = strtolower($className);
            if (($lowerClass === 'static' || $lowerClass === '$this') && $thisObj !== null) {
                $resolvedClass = $thisObj::class;
            } elseif ($lowerClass === 'static' && \is_string($context) && ($callingClass = strstr($context, '::', true)) !== false && self::symbolExists($callingClass)) {
                $resolvedClass = $callingClass;
            } elseif (($lowerClass === 'self' || $lowerClass === 'static' || $lowerClass === '$this') && $declaringClass !== null) {
                $resolvedClass = $declaringClass;
            } elseif ($lowerClass === 'parent' && $declaringClass !== null) {
                $parentClass = get_parent_class($declaringClass);
                $resolvedClass = $parentClass !== false ? $parentClass : $className;
            } else {
                $resolvedClass = self::resolveFqcn($className, $ref);
            }

            if (
                str_starts_with($className, '\\')
                || $resolvedClass !== $className
                || (! self::isBuiltInTypeKeyword($resolvedClass) && self::symbolExists($resolvedClass, true))
            ) {
                return self::createResolvedIdentifier($resolvedClass . '::' . $member);
            }

            return $node;
        }

        $fqcn = self::resolveFqcn($node->name, $ref);

        if (
            str_starts_with($node->name, '\\')
            || $fqcn !== $node->name
            || (! self::isBuiltInTypeKeyword($fqcn) && self::symbolExists($fqcn, true))
        ) {
            return self::createResolvedIdentifier($fqcn);
        }

        return $node;
    }

    private static function createResolvedIdentifier(string $name): IdentifierTypeNode
    {
        $node = new IdentifierTypeNode($name);
        $node->setAttribute(self::RESOLVED_ATTRIBUTE, true);

        return $node;
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     */
    private static function resolveConstType(ConstTypeNode $node, ?string $declaringClass, \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref): ConstTypeNode
    {
        if ($node->getAttribute(self::RESOLVED_ATTRIBUTE) === true) {
            return $node;
        }

        if ($node->constExpr instanceof ConstFetchNode && $node->constExpr->className !== '') {
            $className = $node->constExpr->className;
            $lowerClassName = strtolower($className);

            if (($lowerClassName === 'self' || $lowerClassName === 'static' || $lowerClassName === '$this') && $declaringClass !== null) {
                $resolvedClass = $declaringClass;
            } elseif ($lowerClassName === 'parent' && $declaringClass !== null) {
                $parentClass = get_parent_class($declaringClass);
                $resolvedClass = $parentClass !== false ? $parentClass : $className;
            } else {
                $resolvedClass = self::resolveFqcn($className, $ref);
            }

            $resolvedNode = new ConstTypeNode(new ConstFetchNode($resolvedClass, $node->constExpr->name));
            if (
                str_starts_with($className, '\\')
                || $resolvedClass !== $className
                || (! self::isBuiltInTypeKeyword($resolvedClass) && self::symbolExists($resolvedClass, true))
            ) {
                $resolvedNode->setAttribute(self::RESOLVED_ATTRIBUTE, true);
            }

            return $resolvedNode;
        }

        return $node;
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     */
    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveOffsetAccess(
        OffsetAccessTypeNode $node,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj,
        array $ignoredTemplates = []
    ): TypeNode {
        $baseType = self::resolve($node->type, $context, $thisObj, $ignoredTemplates);
        $offsetType = self::resolve($node->offset, $context, $thisObj, $ignoredTemplates);

        $offsetKey = self::extractOffsetKey($offsetType);

        if ($offsetKey !== null) {
            if ($baseType instanceof ArrayShapeNode) {
                foreach ($baseType->items as $item) {
                    $itemKey = self::extractItemKey($item->keyName);
                    if ((string) $itemKey === (string) $offsetKey) {
                        return $item->valueType;
                    }
                }
            }

            if ($baseType instanceof ConstTypeNode && $baseType->constExpr instanceof ConstFetchNode) {
                $resolvedNode = self::resolveConstantOffsetValue($baseType->constExpr->className, $baseType->constExpr->name, $offsetKey);
                if ($resolvedNode !== null) {
                    return $resolvedNode;
                }
            }
        }

        return new OffsetAccessTypeNode($baseType, $offsetType);
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveArrayShape(
        ArrayShapeNode $node,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj,
        array $ignoredTemplates = []
    ): ArrayShapeNode {
        $ref = self::getReflectionContext($context);
        $items = [];

        foreach ($node->items as $item) {
            /** @var ConstExprIntegerNode|ConstExprStringNode|ConstFetchNode|IdentifierTypeNode|null $keyName */
            $keyName = $item->keyName;

            $className = null;
            $constName = null;

            if ($keyName instanceof ConstFetchNode && $keyName->className !== '') {
                $className = $keyName->className;
                $constName = $keyName->name;
            } elseif ($keyName instanceof IdentifierTypeNode && str_contains($keyName->name, '::')) {
                [$className, $constName] = explode('::', $keyName->name, 2);
            } elseif ($keyName instanceof ConstExprStringNode && str_contains($keyName->value, '::')) {
                [$className, $constName] = explode('::', $keyName->value, 2);
            }

            if ($className !== null && $constName !== null) {
                $lowerClassName = strtolower($className);
                $declaringClass = $ref instanceof \ReflectionMethod ? $ref->getDeclaringClass()->getName() : ($ref instanceof \ReflectionClass ? $ref->getName() : null);

                if ($lowerClassName === 'self' && $declaringClass !== null) {
                    $resolvedClass = $declaringClass;
                } elseif ($lowerClassName === 'parent' && $declaringClass !== null) {
                    $parentClass = get_parent_class($declaringClass);
                    $resolvedClass = $parentClass !== false ? $parentClass : $className;
                } else {
                    $resolvedClass = self::resolveFqcn($className, $ref);
                }

                $resolvedKeyNode = self::resolveConstantKeyValue($resolvedClass, $constName);
                if ($resolvedKeyNode !== null) {
                    $keyName = $resolvedKeyNode;
                }
            }

            $items[] = new ArrayShapeItemNode(
                $keyName,
                $item->optional,
                self::resolve($item->valueType, $context, $thisObj, $ignoredTemplates)
            );
        }

        if ($node->sealed) {
            return ArrayShapeNode::createSealed($items, $node->kind);
        }

        $unsealedType = null;
        if ($node->unsealedType !== null) {
            $rawKey = $node->unsealedType->keyType;
            $unsealedKey = $rawKey !== null ? self::resolve($rawKey, $context, $thisObj, $ignoredTemplates) : null;
            $valIgnored = $ignoredTemplates;
            if ($rawKey instanceof TemplateDeclarationTypeNode) {
                $valIgnored[$rawKey->name] = true;
            }
            $unsealedValue = self::resolve($node->unsealedType->valueType, $context, $thisObj, $valIgnored);
            $unsealedType = new ArrayShapeUnsealedTypeNode($unsealedValue, $unsealedKey);
        }

        return ArrayShapeNode::createUnsealed($items, $unsealedType, $node->kind);
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveObjectShape(
        ObjectShapeNode $node,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj,
        array $ignoredTemplates = []
    ): ObjectShapeNode {
        $items = [];
        foreach ($node->items as $item) {
            $items[] = new ObjectShapeItemNode(
                $item->keyName,
                $item->optional,
                self::resolve($item->valueType, $context, $thisObj, $ignoredTemplates)
            );
        }

        return new ObjectShapeNode($items);
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod|string $context
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveCallable(
        CallableTypeNode $node,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod|string $context,
        ?object $thisObj,
        array $ignoredTemplates = []
    ): CallableTypeNode {
        $innerIgnored = $ignoredTemplates;
        foreach ($node->templateTypes as $tTag) {
            $innerIgnored[$tTag->name] = true;
        }

        $resolvedTemplateTypes = [];
        foreach ($node->templateTypes as $tTag) {
            $resolvedBound = $tTag->bound !== null
                ? self::resolve($tTag->bound, $context, $thisObj, $innerIgnored)
                : null;
            $resolvedDefault = $tTag->default !== null
                ? self::resolve($tTag->default, $context, $thisObj, $innerIgnored)
                : null;
            $resolvedLowerBound = $tTag->lowerBound !== null
                ? self::resolve($tTag->lowerBound, $context, $thisObj, $innerIgnored)
                : null;
            $resolvedTemplateTypes[] = new \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode(
                $tTag->name,
                $resolvedBound,
                $tTag->description,
                $resolvedDefault,
                $resolvedLowerBound
            );
        }

        $resolvedParameters = [];
        foreach ($node->parameters as $param) {
            $resolvedParameters[] = new CallableTypeParameterNode(
                self::resolve($param->type, $context, $thisObj, $innerIgnored),
                $param->isReference,
                $param->isVariadic,
                $param->parameterName,
                $param->isOptional
            );
        }

        $resolvedReturnType = self::resolve($node->returnType, $context, $thisObj, $innerIgnored);

        return new CallableTypeNode($node->identifier, $resolvedParameters, $resolvedReturnType, $resolvedTemplateTypes);
    }

    private static function resolveConstTypeForFile(ConstTypeNode $node, string $file, ?string $namespace = null, bool $autoload = true): ConstTypeNode
    {
        if ($node->getAttribute(self::RESOLVED_ATTRIBUTE) === true) {
            return clone $node;
        }

        if ($node->constExpr instanceof ConstFetchNode && $node->constExpr->className !== '') {
            $className = $node->constExpr->className;
            $lowerClassName = strtolower($className);

            if ($lowerClassName === 'self' || $lowerClassName === 'parent') {
                $resolvedClass = $className;
            } else {
                $resolvedClass = self::resolveFqcnForFile($className, $file, $autoload, $namespace);
            }

            $resolvedNode = new ConstTypeNode(new ConstFetchNode($resolvedClass, $node->constExpr->name));
            if (
                str_starts_with($className, '\\')
                || $resolvedClass !== $className
                || (! self::isBuiltInTypeKeyword($resolvedClass) && self::symbolExists($resolvedClass, $autoload))
            ) {
                $resolvedNode->setAttribute(self::RESOLVED_ATTRIBUTE, true);
            }

            return $resolvedNode;
        }

        return clone $node;
    }

    /**
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveOffsetAccessForFile(
        OffsetAccessTypeNode $node,
        string $file,
        ?string $namespace = null,
        bool $autoload = true,
        array $ignoredTemplates = []
    ): TypeNode {
        $baseType = self::resolveForFile($node->type, $file, $namespace, $autoload, $ignoredTemplates);
        $offsetType = self::resolveForFile($node->offset, $file, $namespace, $autoload, $ignoredTemplates);

        $offsetKey = self::extractOffsetKey($offsetType);

        if ($offsetKey !== null) {
            if ($baseType instanceof ArrayShapeNode) {
                foreach ($baseType->items as $item) {
                    $itemKey = self::extractItemKey($item->keyName);
                    if ((string) $itemKey === (string) $offsetKey) {
                        return $item->valueType;
                    }
                }
            }

            if ($baseType instanceof ConstTypeNode && $baseType->constExpr instanceof ConstFetchNode) {
                $resolvedNode = self::resolveConstantOffsetValue($baseType->constExpr->className, $baseType->constExpr->name, $offsetKey, $autoload);
                if ($resolvedNode !== null) {
                    return $resolvedNode;
                }
            }
        }

        return new OffsetAccessTypeNode($baseType, $offsetType);
    }

    /**
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveArrayShapeForFile(
        ArrayShapeNode $node,
        string $file,
        ?string $namespace = null,
        bool $autoload = true,
        array $ignoredTemplates = []
    ): ArrayShapeNode {
        $items = [];
        foreach ($node->items as $item) {
            /** @var ConstExprIntegerNode|ConstExprStringNode|ConstFetchNode|IdentifierTypeNode|null $keyName */
            $keyName = $item->keyName;

            $className = null;
            $constName = null;

            if ($keyName instanceof ConstFetchNode && $keyName->className !== '') {
                $className = $keyName->className;
                $constName = $keyName->name;
            } elseif ($keyName instanceof IdentifierTypeNode && str_contains($keyName->name, '::')) {
                [$className, $constName] = explode('::', $keyName->name, 2);
            } elseif ($keyName instanceof ConstExprStringNode && str_contains($keyName->value, '::')) {
                [$className, $constName] = explode('::', $keyName->value, 2);
            }

            if ($className !== null && $constName !== null) {
                $lowerClassName = strtolower($className);

                if ($lowerClassName !== 'self' && $lowerClassName !== 'parent') {
                    $resolvedClass = self::resolveFqcnForFile($className, $file, $autoload, $namespace);
                    $resolvedKeyNode = self::resolveConstantKeyValue($resolvedClass, $constName, $autoload);
                    if ($resolvedKeyNode !== null) {
                        $keyName = $resolvedKeyNode;
                    }
                }
            }

            $items[] = new ArrayShapeItemNode(
                $keyName,
                $item->optional,
                self::resolveForFile($item->valueType, $file, $namespace, $autoload, $ignoredTemplates)
            );
        }

        if ($node->sealed) {
            return ArrayShapeNode::createSealed($items, $node->kind);
        }

        $unsealedType = null;
        if ($node->unsealedType !== null) {
            $rawKey = $node->unsealedType->keyType;
            $unsealedKey = $rawKey !== null ? self::resolveForFile($rawKey, $file, $namespace, $autoload, $ignoredTemplates) : null;
            $valIgnored = $ignoredTemplates;
            if ($rawKey instanceof TemplateDeclarationTypeNode) {
                $valIgnored[$rawKey->name] = true;
            }
            $unsealedValue = self::resolveForFile($node->unsealedType->valueType, $file, $namespace, $autoload, $valIgnored);
            $unsealedType = new ArrayShapeUnsealedTypeNode($unsealedValue, $unsealedKey);
        }

        return ArrayShapeNode::createUnsealed($items, $unsealedType, $node->kind);
    }

    /**
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveObjectShapeForFile(
        ObjectShapeNode $node,
        string $file,
        ?string $namespace = null,
        bool $autoload = true,
        array $ignoredTemplates = []
    ): ObjectShapeNode {
        $items = [];
        foreach ($node->items as $item) {
            $items[] = new ObjectShapeItemNode(
                $item->keyName,
                $item->optional,
                self::resolveForFile($item->valueType, $file, $namespace, $autoload, $ignoredTemplates)
            );
        }

        return new ObjectShapeNode($items);
    }

    /**
     * @param array<string, true> $ignoredTemplates
     */
    private static function resolveCallableForFile(
        CallableTypeNode $node,
        string $file,
        ?string $namespace = null,
        bool $autoload = true,
        array $ignoredTemplates = []
    ): CallableTypeNode {
        $innerIgnored = $ignoredTemplates;
        foreach ($node->templateTypes as $tTag) {
            $innerIgnored[$tTag->name] = true;
        }

        $resolvedTemplateTypes = [];
        foreach ($node->templateTypes as $tTag) {
            $resolvedBound = $tTag->bound !== null
                ? self::resolveForFile($tTag->bound, $file, $namespace, $autoload, $innerIgnored)
                : null;
            $resolvedDefault = $tTag->default !== null
                ? self::resolveForFile($tTag->default, $file, $namespace, $autoload, $innerIgnored)
                : null;
            $resolvedLowerBound = $tTag->lowerBound !== null
                ? self::resolveForFile($tTag->lowerBound, $file, $namespace, $autoload, $innerIgnored)
                : null;
            $resolvedTemplateTypes[] = new \PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode(
                $tTag->name,
                $resolvedBound,
                $tTag->description,
                $resolvedDefault,
                $resolvedLowerBound
            );
        }

        $resolvedParameters = [];
        foreach ($node->parameters as $param) {
            $resolvedParameters[] = new CallableTypeParameterNode(
                self::resolveForFile($param->type, $file, $namespace, $autoload, $innerIgnored),
                $param->isReference,
                $param->isVariadic,
                $param->parameterName,
                $param->isOptional
            );
        }

        $resolvedReturnType = self::resolveForFile($node->returnType, $file, $namespace, $autoload, $innerIgnored);

        return new CallableTypeNode($node->identifier, $resolvedParameters, $resolvedReturnType, $resolvedTemplateTypes);
    }

    private static function extractOffsetKey(TypeNode $offsetType): string|int|null
    {
        if ($offsetType instanceof ConstTypeNode) {
            $expr = $offsetType->constExpr;
            if ($expr instanceof ConstExprStringNode) {
                return $expr->value;
            }
            if ($expr instanceof ConstExprIntegerNode) {
                return (int) $expr->value;
            }
        }
        if ($offsetType instanceof IdentifierTypeNode) {
            return $offsetType->name;
        }

        return null;
    }

    private static function extractItemKey(mixed $keyName): string|int|null
    {
        if ($keyName instanceof ConstExprStringNode) {
            return $keyName->value;
        }
        if ($keyName instanceof IdentifierTypeNode) {
            return $keyName->name;
        }
        if ($keyName instanceof ConstExprIntegerNode) {
            return (int) $keyName->value;
        }

        return null;
    }

    /**
     * Resolves and caches class constant values in memory.
     */
    private static function getClassConstant(string $fqcn, string $constName, bool $autoload = true): mixed
    {
        if ($fqcn === '') {
            return \defined($constName) ? \constant($constName) : null;
        }

        if (! isset(self::$classConstantCache[$fqcn][$constName]) && ! \array_key_exists($constName, self::$classConstantCache[$fqcn] ?? [])) {
            if (! $autoload && ! self::symbolExists($fqcn, false)) {
                return null;
            }

            $val = null;
            if (self::symbolExists($fqcn, $autoload)) {
                try {
                    /** @var class-string<object> $fqcn */
                    $refClass = new \ReflectionClass($fqcn);
                    if ($refClass->hasConstant($constName)) {
                        $val = $refClass->getConstant($constName);
                    }
                } catch (\ReflectionException $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                }
            }
            self::$classConstantCache[$fqcn][$constName] = $val;
        }

        return self::$classConstantCache[$fqcn][$constName];
    }

    public static function resolveConstantOffsetValue(string $fqcn, string $constName, string|int $offsetKey, bool $autoload = true): ?TypeNode
    {
        $constValue = self::getClassConstant($fqcn, $constName, $autoload);
        if (\is_array($constValue) && \array_key_exists($offsetKey, $constValue)) {
            $val = $constValue[$offsetKey];
            if (\is_string($val)) {
                return new ConstTypeNode(new ConstExprStringNode($val, ConstExprStringNode::SINGLE_QUOTED));
            }
            if (\is_int($val)) {
                return new ConstTypeNode(new ConstExprIntegerNode((string) $val));
            }
            if (\is_float($val)) {
                return new ConstTypeNode(new \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode((string) $val));
            }
            if ($val === true) {
                return new ConstTypeNode(new \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode());
            }
            if ($val === false) {
                return new ConstTypeNode(new \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode());
            }
            if ($val === null) {
                return new ConstTypeNode(new \PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode());
            }
        }

        return null;
    }

    public static function resolveConstantKeyValue(string $fqcn, string $constName, bool $autoload = true): ConstExprStringNode|ConstExprIntegerNode|null
    {
        $val = self::getClassConstant($fqcn, $constName, $autoload);
        if (\is_string($val)) {
            return new ConstExprStringNode($val, ConstExprStringNode::SINGLE_QUOTED);
        }
        if (\is_int($val)) {
            return new ConstExprIntegerNode((string) $val);
        }

        return null;
    }

    /**
     * Seeds file metadata directly from StreamWrapper.
     *
     * @param array<string, string> $imports
     * @param array<string, array<int, string>> $classTraitUseDocs
     * @param array<int, array<int, string>> $anonymousTraitUseDocs
     * @param array<string, array<string, string>> $namespaceImports
     * @param list<array{start: int, end: int, ns: string}> $namespaceRanges
     * @param array<string, string> $functionImports
     * @param array<string, array<string, string>> $namespaceFunctionImports
     */
    public static function seedFileMetadata(
        string $fileName,
        string $namespace,
        array $imports,
        array $classTraitUseDocs = [],
        array $anonymousTraitUseDocs = [],
        array $namespaceImports = [],
        array $namespaceRanges = [],
        array $functionImports = [],
        array $namespaceFunctionImports = []
    ): void {
        if ($fileName !== '') {
            $fileName = str_replace('\\', '/', $fileName);
            self::$fileNamespaces[$fileName] = $namespace;
            self::$fileUseImports[$fileName] = $imports;
            self::$fileNamespaceUseImports[$fileName] = $namespaceImports !== []
                ? $namespaceImports
                : [$namespace => $imports];
            self::$fileFunctionImports[$fileName] = $functionImports;
            self::$fileNamespaceFunctionImports[$fileName] = $namespaceFunctionImports !== []
                ? $namespaceFunctionImports
                : [$namespace => $functionImports];

            if ($namespaceRanges !== []) {
                self::$fileNamespaceRanges[$fileName] = $namespaceRanges;
            } else {
                unset(self::$fileNamespaceRanges[$fileName]);
            }

            foreach ($classTraitUseDocs as $className => $docs) {
                self::$classTraitUseDocs[$className] = $docs;
            }

            if ($anonymousTraitUseDocs !== []) {
                self::$anonymousTraitUseDocs[$fileName] = $anonymousTraitUseDocs;
            }
        }
    }

    private static function readFileSourceForMetadata(string $fileName): string|false
    {
        $source = @file_get_contents($fileName);
        if ($source !== false && StreamWrapper::hasPreprocessorExtension($fileName)) {
            return StreamWrapper::preprocessSource($source, $fileName);
        }

        return $source;
    }

    /**
     * Returns all inline trait use statement docblock strings declared inside a class.
     *
     * @return array<int, string>
     */
    public static function getClassTraitUseDocs(string $className): array
    {
        if (isset(self::$classTraitUseDocs[$className])) {
            return self::$classTraitUseDocs[$className];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! trait_exists($className)) {
            return self::$classTraitUseDocs[$className] = [];
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            $fileName = $ref->getFileName();
            if ($fileName !== false) {
                $normalizedFile = str_replace('\\', '/', $fileName);

                if ($ref->isAnonymous()) {
                    $startLine = $ref->getStartLine();
                    $endLine = $ref->getEndLine();

                    if ($startLine === false || $endLine === false) {
                        return self::$classTraitUseDocs[$className] = [];
                    }

                    if (! isset(self::$anonymousTraitUseDocs[$normalizedFile]) && file_exists($fileName)) {
                        $source = self::readFileSourceForMetadata($fileName);
                        if ($source !== false) {
                            self::parseFileMetadata($fileName, $source);
                        }
                    }

                    if (isset(self::$anonymousTraitUseDocs[$normalizedFile][$startLine])) {
                        return self::$classTraitUseDocs[$className] = self::$anonymousTraitUseDocs[$normalizedFile][$startLine];
                    }

                    if (isset(self::$anonymousTraitUseDocs[$normalizedFile])) {
                        foreach (self::$anonymousTraitUseDocs[$normalizedFile] as $line => $docs) {
                            if ($line >= $startLine && $line <= $endLine) {
                                return self::$classTraitUseDocs[$className] = $docs;
                            }
                        }

                        $bestMatch = null;
                        $minDiff = PHP_INT_MAX;
                        foreach (self::$anonymousTraitUseDocs[$normalizedFile] as $line => $docs) {
                            $diff = abs($line - $startLine);
                            if ($diff <= 5 && $diff < $minDiff) {
                                $minDiff = $diff;
                                $bestMatch = $docs;
                            }
                        }

                        if ($bestMatch !== null) {
                            return self::$classTraitUseDocs[$className] = $bestMatch;
                        }
                    }

                    return self::$classTraitUseDocs[$className] = [];
                }

                if (file_exists($fileName)) {
                    $source = self::readFileSourceForMetadata($fileName);
                    if ($source !== false) {
                        self::parseFileMetadata($fileName, $source);
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection errors
        }

        return self::$classTraitUseDocs[$className] ?? [];
    }

    /**
     * Returns use imports for the declaring file of a Reflection object.
     *
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     *
     * @return array<string, string>
     */
    public static function getUseImports(\ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref): array
    {
        $fileName = $ref->getFileName();
        if ($fileName === false || ! file_exists($fileName)) {
            return [];
        }

        return self::getUseImportsFromFile($fileName);
    }

    /**
     * Extracts and caches use imports directly from a file path, optionally scoped to a namespace.
     *
     * @return array<string, string>
     */
    public static function getUseImportsFromFile(string $fileName, ?string $namespace = null): array
    {
        if ($fileName === '') {
            return [];
        }

        $fileName = str_replace('\\', '/', $fileName);

        if (! isset(self::$fileUseImports[$fileName])) {
            if (! file_exists($fileName)) {
                return [];
            }

            $source = self::readFileSourceForMetadata($fileName);
            if ($source === false) {
                return self::$fileUseImports[$fileName] = [];
            }

            self::parseFileMetadata($fileName, $source);
        }

        if ($namespace !== null && isset(self::$fileNamespaceUseImports[$fileName])) {
            return self::$fileNamespaceUseImports[$fileName][$namespace] ?? [];
        }

        return self::$fileUseImports[$fileName] ?? [];
    }

    /**
     * Extracts and caches `use function` imports directly from a file path, optionally scoped to a namespace.
     *
     * @return array<string, string>
     */
    public static function getFunctionImportsFromFile(string $fileName, ?string $namespace = null): array
    {
        if ($fileName === '') {
            return [];
        }

        $fileName = str_replace('\\', '/', $fileName);

        if (! isset(self::$fileUseImports[$fileName])) {
            if (! file_exists($fileName)) {
                return [];
            }

            $source = self::readFileSourceForMetadata($fileName);
            if ($source === false) {
                self::$fileUseImports[$fileName] = [];
                self::$fileFunctionImports[$fileName] = [];

                return [];
            }

            self::parseFileMetadata($fileName, $source);
        }

        if ($namespace !== null && isset(self::$fileNamespaceFunctionImports[$fileName])) {
            return self::$fileNamespaceFunctionImports[$fileName][$namespace] ?? [];
        }

        return self::$fileFunctionImports[$fileName] ?? [];
    }

    /**
     * Resolves a function name using Reflection context (`use function` imports, namespace, and global fallback).
     *
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     */
    public static function resolveFunctionName(string $name, \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $fileName = $ref->getFileName();
        $namespace = $fileName !== false && $fileName !== ''
            ? self::resolveNamespaceFromReflection($ref, $fileName)
            : match (true) {
                $ref instanceof \ReflectionClass => $ref->getNamespaceName(),
                $ref instanceof \ReflectionMethod => $ref->getDeclaringClass()->getNamespaceName(),
                $ref instanceof \ReflectionFunction => $ref->getNamespaceName(),
            };

        if ($fileName !== false && $fileName !== '') {
            return self::resolveFunctionNameForFile($name, $fileName, $namespace);
        }

        return self::resolveFunctionFromImportsAndNamespace($name, [], [], $namespace);
    }

    /**
     * Resolves a function name using file context (`use function` imports, class/namespace `use` imports, namespace, and global fallback).
     */
    public static function resolveFunctionNameForFile(string $name, string $file, ?string $namespace = null): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        $file = str_replace('\\', '/', $file);
        $funcImports = self::getFunctionImportsFromFile($file, $namespace);
        $classImports = self::getUseImportsFromFile($file, $namespace);
        $resolvedNamespace = $namespace ?? self::getNamespaceFromFile($file);

        return self::resolveFunctionFromImportsAndNamespace($name, $funcImports, $classImports, $resolvedNamespace);
    }

    /**
     * @param array<string, string> $funcImports
     * @param array<string, string> $classImports
     */
    private static function resolveFunctionFromImportsAndNamespace(
        string $name,
        array $funcImports,
        array $classImports,
        string $namespace
    ): string {
        if (isset($funcImports[$name])) {
            return $funcImports[$name];
        }

        if (str_contains($name, '\\')) {
            [$firstPart, $subPart] = explode('\\', $name, 2);
            if (isset($classImports[$firstPart])) {
                $candidate = $classImports[$firstPart] . '\\' . $subPart;
                if (\function_exists($candidate)) {
                    return $candidate;
                }
            }

            if ($namespace !== '') {
                $namespacedFn = $namespace . '\\' . $name;
                if (\function_exists($namespacedFn)) {
                    return $namespacedFn;
                }
            }

            if (\function_exists($name)) {
                return $name;
            }

            return $namespace !== '' ? $namespace . '\\' . $name : $name;
        }

        if ($namespace !== '') {
            $namespacedFn = $namespace . '\\' . $name;
            if (\function_exists($namespacedFn)) {
                return $namespacedFn;
            }
        }

        if (\function_exists($name)) {
            return $name;
        }

        return $namespace !== '' ? $namespace . '\\' . $name : $name;
    }

    /**
     * Finds the innermost enclosing named function or method (`Class::method`) at the given line in a file.
     */
    public static function findEnclosingCallableForLine(string $fileName, int $line): ?string
    {
        if ($fileName === '' || $line <= 0) {
            return null;
        }

        $normalizedFile = str_replace('\\', '/', $fileName);

        if (! isset(self::$fileCallableRanges[$normalizedFile])) {
            self::$fileCallableRanges[$normalizedFile] = [];
            if (file_exists($fileName)) {
                $source = self::readFileSourceForMetadata($fileName);
                if ($source !== false) {
                    try {
                        $stmts = StreamWrapper::getParser()->parse($source);
                        if ($stmts !== null) {
                            self::collectCallableRangesFromStmts($stmts, '', self::$fileCallableRanges[$normalizedFile]);
                        }
                    } catch (\Throwable $e) {
                        DebugLog::swallowed($e); // @codeCoverageIgnore
                    }
                }
            }
        }

        $bestCallable = null;
        $bestSpan = PHP_INT_MAX;

        foreach (self::$fileCallableRanges[$normalizedFile] as $range) {
            if ($line >= $range['start'] && $line <= $range['end']) {
                $span = $range['end'] - $range['start'];
                if ($span <= $bestSpan) {
                    $bestSpan = $span;
                    $bestCallable = $range['callable'];
                }
            }
        }

        return $bestCallable;
    }

    /**
     * @param array<\PhpParser\Node\Stmt> $stmts
     * @param list<array{start: int, end: int, callable: string}> $ranges
     */
    private static function collectCallableRangesFromStmts(array $stmts, string $namespace, array &$ranges): void
    {
        foreach ($stmts as $stmt) {
            if ($stmt instanceof \PhpParser\Node\Stmt\Namespace_) {
                $ns = $stmt->name !== null ? $stmt->name->toString() : '';
                self::collectCallableRangesFromStmts($stmt->stmts, $ns, $ranges);
            } elseif ($stmt instanceof \PhpParser\Node\Stmt\Function_) {
                $fnName = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
                $ranges[] = [
                    'start' => $stmt->getStartLine(),
                    'end' => $stmt->getEndLine(),
                    'callable' => $fnName,
                ];
            } elseif (
                (
                    $stmt instanceof \PhpParser\Node\Stmt\Class_
                    || $stmt instanceof \PhpParser\Node\Stmt\Trait_
                    || $stmt instanceof \PhpParser\Node\Stmt\Enum_
                )
                && $stmt->name !== null
            ) {
                $className = $namespace !== '' ? $namespace . '\\' . $stmt->name->toString() : $stmt->name->toString();
                foreach ($stmt->stmts as $member) {
                    if ($member instanceof \PhpParser\Node\Stmt\ClassMethod) {
                        $ranges[] = [
                            'start' => $member->getStartLine(),
                            'end' => $member->getEndLine(),
                            'callable' => $className . '::' . $member->name->toString(),
                        ];
                    }
                }
            }
        }
    }

    /**
     * Extracts and caches the namespace directly from a file path.
     */
    public static function getNamespaceFromFile(string $fileName): string
    {
        if ($fileName === '') {
            return '';
        }

        $fileName = str_replace('\\', '/', $fileName);

        if (isset(self::$fileNamespaces[$fileName])) {
            return self::$fileNamespaces[$fileName];
        }

        if (! file_exists($fileName)) {
            return '';
        }

        $source = self::readFileSourceForMetadata($fileName);
        if ($source === false) {
            return self::$fileNamespaces[$fileName] = '';
        }

        self::parseFileMetadata($fileName, $source);

        return self::$fileNamespaces[$fileName] ?? '';
    }

    /**
     * Resolves a short class name to its fully qualified class name (FQCN) using Reflection context.
     * Routes directly to 2D file cache when file metadata exists, avoiding string key concatenations.
     *
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     */
    public static function resolveFqcn(string $name, \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref): string
    {
        $lower = strtolower($name);
        if (self::isBuiltInTypeKeyword($name)) {
            if (! isset(self::OVERRIDABLE_SCALAR_ALIASES[$lower]) || $name === $lower) {
                return $name;
            }
        }

        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (! ClassNameValidator::isValid($name)) {
            return $name;
        }

        $fileName = $ref->getFileName();
        if ($fileName !== false && $fileName !== '') {
            $namespace = self::resolveNamespaceFromReflection($ref, $fileName);

            return self::resolveFqcnForFile($name, $fileName, true, $namespace);
        }

        $contextKey = $ref instanceof \ReflectionMethod
            ? $ref->getDeclaringClass()->getName()
            : $ref->getName();

        if (isset(self::$fqcnCache[$contextKey][$name])) {
            return self::$fqcnCache[$contextKey][$name];
        }

        $namespace = match (true) {
            $ref instanceof \ReflectionClass => $ref->getNamespaceName(),
            $ref instanceof \ReflectionMethod => $ref->getDeclaringClass()->getNamespaceName(),
            $ref instanceof \ReflectionFunction => $ref->getNamespaceName(),
        };

        $resolved = self::resolveNameFromImportsAndNamespace($name, [], $namespace, true);

        if (isset(self::OVERRIDABLE_SCALAR_ALIASES[$lower]) && $resolved === $name && ! self::symbolExists($name)) {
            return self::$fqcnCache[$contextKey][$name] = $name;
        }

        return self::$fqcnCache[$contextKey][$name] = $resolved;
    }

    /**
     * Resolves a short class name to its FQCN purely based on file context with 2D caching.
     */
    public static function resolveFqcnForFile(string $name, string $file, bool $autoload = true, ?string $namespace = null): string
    {
        $file = str_replace('\\', '/', $file);
        $lower = strtolower($name);

        if (self::isBuiltInTypeKeyword($name)) {
            if (! isset(self::OVERRIDABLE_SCALAR_ALIASES[$lower]) || $name === $lower) {
                return $name;
            }
        }

        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (! ClassNameValidator::isValid($name)) {
            return $name;
        }

        $cacheKey = ($namespace !== null ? $namespace . '|' : '') . ($autoload ? $name : ($name . ':no_auto'));
        if (isset(self::$fileFqcnCache[$file][$cacheKey])) {
            return self::$fileFqcnCache[$file][$cacheKey];
        }

        $imports = self::getUseImportsFromFile($file, $namespace);
        $resolvedNamespace = $namespace ?? self::getNamespaceFromFile($file);

        $resolved = self::resolveNameFromImportsAndNamespace($name, $imports, $resolvedNamespace, $autoload);

        if (isset(self::OVERRIDABLE_SCALAR_ALIASES[$lower]) && $resolved === $name && ! self::symbolExists($name, $autoload)) {
            return self::$fileFqcnCache[$file][$cacheKey] = $name;
        }

        return self::$fileFqcnCache[$file][$cacheKey] = $resolved;
    }

    /**
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     */
    private static function resolveNamespaceFromReflection(\ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref, string $fileName): string
    {
        $normalizedFile = str_replace('\\', '/', $fileName);

        if (! isset(self::$fileUseImports[$normalizedFile]) && file_exists($fileName)) {
            $source = self::readFileSourceForMetadata($fileName);
            if ($source !== false) {
                self::parseFileMetadata($fileName, $source);
            }
        }

        if (isset(self::$fileNamespaceRanges[$normalizedFile])) {
            $ranges = self::$fileNamespaceRanges[$normalizedFile];
            if (\count($ranges) === 1) {
                return $ranges[0]['ns'];
            }

            $startLine = $ref->getStartLine();
            if ($startLine !== false) {
                foreach ($ranges as $range) {
                    if ($startLine >= $range['start'] && $startLine <= $range['end']) {
                        return $range['ns'];
                    }
                }
            }
        }

        if (isset(self::$fileNamespaces[$normalizedFile])) {
            return self::$fileNamespaces[$normalizedFile];
        }

        return match (true) {
            $ref instanceof \ReflectionClass => $ref->getNamespaceName(),
            $ref instanceof \ReflectionMethod => $ref->getDeclaringClass()->getNamespaceName(),
            $ref instanceof \ReflectionFunction => $ref->getNamespaceName(),
        };
    }

    /**
     * Common name resolution algorithm adhering to PHP standard name resolution rules.
     *
     * @param array<string, string> $imports
     */
    private static function resolveNameFromImportsAndNamespace(
        string $name,
        array $imports,
        string $namespace,
        bool $autoload = true
    ): string {
        if (isset($imports[$name])) {
            return $imports[$name];
        }

        if (! str_contains($name, '\\')) {
            if ($namespace !== '') {
                $namespacedClass = $namespace . '\\' . $name;
                if (self::symbolExists($namespacedClass, $autoload)) {
                    return $namespacedClass;
                }
            }

            if (self::symbolExists($name, $autoload)) {
                return $name;
            }

            return $name;
        }

        if (self::symbolExists($name, $autoload)) {
            return $name;
        }

        [$firstPart, $subPart] = explode('\\', $name, 2);
        if (isset($imports[$firstPart])) {
            $candidate = $imports[$firstPart] . '\\' . $subPart;
            if (self::symbolExists($candidate, $autoload)) {
                return $candidate;
            }
        }

        if ($namespace !== '') {
            $namespacedClass = $namespace . '\\' . $name;
            if (self::symbolExists($namespacedClass, $autoload)) {
                return $namespacedClass;
            }
        }

        return $name;
    }

    /**
     * Checks in-memory symbol tables before optionally invoking autoloader.
     */
    private static function symbolExists(string $symbol, bool $autoload = true): bool
    {
        if (isset(self::$symbolExistsCache[$symbol])) {
            return self::$symbolExistsCache[$symbol];
        }

        if (
            class_exists($symbol, false)
            || interface_exists($symbol, false)
            || enum_exists($symbol, false)
            || trait_exists($symbol, false)
        ) {
            return self::$symbolExistsCache[$symbol] = true;
        }

        if (! $autoload) {
            return false;
        }

        if (class_exists($symbol, true) || self::nonClassSymbolExistsNoAutoload($symbol)) {
            return self::$symbolExistsCache[$symbol] = true;
        }

        return self::$symbolExistsCache[$symbol] = false;
    }

    private static function nonClassSymbolExistsNoAutoload(string $symbol): bool
    {
        return interface_exists($symbol, false)
            || enum_exists($symbol, false)
            || trait_exists($symbol, false);
    }

    /**
     * Checks if a type name is a built-in PHP or PHPDoc type keyword.
     */
    public static function isBuiltInTypeKeyword(string $name): bool
    {
        return isset(self::BUILTIN_TYPE_KEYWORDS[$name]) || isset(self::BUILTIN_TYPE_KEYWORDS[strtolower($name)]);
    }

    /**
     * Fast C-level token scanner using PhpToken (PHP 8.0+) to extract namespace,
     * use imports, and trait docblocks in microseconds without PhpParser AST overhead.
     */
    public static function parseFileMetadata(string $fileName, string $source): void
    {
        $normalizedFile = str_replace('\\', '/', $fileName);
        self::$fileNamespaces[$normalizedFile] = '';
        self::$fileUseImports[$normalizedFile] = [];
        self::$fileNamespaceUseImports[$normalizedFile] = [];
        self::$fileFunctionImports[$normalizedFile] = [];
        self::$fileNamespaceFunctionImports[$normalizedFile] = [];
        self::$anonymousTraitUseDocs[$normalizedFile] = [];
        unset(self::$fileNamespaceRanges[$normalizedFile]);

        try {
            $tokens = \PhpToken::tokenize($source);
            $count = \count($tokens);
            $namespace = '';
            $imports = [];
            $allImports = [];
            $namespaceImports = [];
            $funcImports = [];
            $allFuncImports = [];
            $namespaceFuncImports = [];
            $namespaceRanges = [];
            $hasSeenNamespace = false;
            $currentNsStartLine = 1;

            /** @var list<array{type: 'named'|'anon', name?: ?string, line?: ?int, depth: int}> $classStack */
            $classStack = [];
            /** @var array{type: 'named'|'anon', name?: ?string, line?: ?int}|null $pendingClass */
            $pendingClass = null;
            $braceDepth = 0;

            for ($i = 0; $i < $count; $i++) {
                $token = $tokens[$i];

                if ($token->id === T_NAMESPACE) {
                    if ($hasSeenNamespace) {
                        $namespaceImports[$namespace] = $imports;
                        $namespaceFuncImports[$namespace] = $funcImports;
                        $namespaceRanges[] = [
                            'start' => $currentNsStartLine,
                            'end' => max($currentNsStartLine, $token->line - 1),
                            'ns' => $namespace,
                        ];
                    } elseif ($imports !== []) {
                        $namespaceImports[$namespace] = $imports;
                        $namespaceFuncImports[$namespace] = $funcImports;
                    } elseif ($funcImports !== []) {
                        $namespaceFuncImports[$namespace] = $funcImports;
                    }

                    $hasSeenNamespace = true;
                    $currentNsStartLine = $token->line;
                    $imports = [];
                    $funcImports = [];

                    $nsParts = [];
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j]->text === ';' || $tokens[$j]->text === '{') {
                            $i = $j;

                            break;
                        }
                        if ($tokens[$j]->id === T_NAME_QUALIFIED || $tokens[$j]->id === T_STRING || $tokens[$j]->id === T_NS_SEPARATOR) {
                            $nsParts[] = $tokens[$j]->text;
                        }
                    }
                    $namespace = trim(implode('', $nsParts));
                    self::$fileNamespaces[$normalizedFile] = $namespace;

                    continue;
                }

                $isClassLike = $token->id === T_CLASS || $token->id === T_INTERFACE || $token->id === T_TRAIT || (\defined('T_ENUM') && $token->id === T_ENUM);

                if ($isClassLike) {
                    $isClassConst = false;
                    for ($prev = $i - 1; $prev >= 0; $prev--) {
                        if ($tokens[$prev]->id === T_WHITESPACE || $tokens[$prev]->id === T_COMMENT) {
                            continue;
                        }
                        if ($tokens[$prev]->id === T_DOUBLE_COLON) {
                            $isClassConst = true;
                        }

                        break;
                    }

                    if ($isClassConst) {
                        continue;
                    }

                    $nameToken = null;
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j]->id === T_WHITESPACE || $tokens[$j]->id === T_COMMENT || $tokens[$j]->id === T_DOC_COMMENT) {
                            continue;
                        }
                        if ($tokens[$j]->id === T_STRING) {
                            $nameToken = $tokens[$j];
                        }

                        break;
                    }

                    if ($nameToken !== null) {
                        $className = $namespace !== '' ? $namespace . '\\' . $nameToken->text : $nameToken->text;
                        self::$classTraitUseDocs[$className] = [];
                        $pendingClass = ['type' => 'named', 'name' => $className];
                    } elseif ($token->id === T_CLASS) {
                        $pendingClass = ['type' => 'anon', 'line' => $token->line];
                    }

                    continue;
                }

                if ($token->text === '{' || $token->id === T_CURLY_OPEN || $token->id === T_DOLLAR_OPEN_CURLY_BRACES) {
                    $braceDepth++;
                    if ($pendingClass !== null) {
                        $classStack[] = [
                            'type' => $pendingClass['type'],
                            'name' => $pendingClass['name'] ?? null,
                            'line' => $pendingClass['line'] ?? null,
                            'depth' => $braceDepth,
                        ];
                        $pendingClass = null;
                    }

                    continue;
                }

                if ($token->text === '}') {
                    if ($classStack !== []) {
                        $top = end($classStack);
                        if ($braceDepth === $top['depth']) {
                            array_pop($classStack);
                        }
                    }
                    $braceDepth--;

                    continue;
                }

                if ($token->id === T_USE) {
                    $isClosureUse = false;
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j]->id === T_WHITESPACE || $tokens[$j]->id === T_COMMENT) {
                            continue;
                        }
                        if ($tokens[$j]->text === '(') {
                            $isClosureUse = true;
                        }

                        break;
                    }

                    if ($isClosureUse) {
                        continue;
                    }

                    if ($classStack !== []) {
                        for ($k = $i - 1; $k >= 0; $k--) {
                            if ($tokens[$k]->id === T_DOC_COMMENT) {
                                $top = end($classStack);
                                if ($top['type'] === 'named' && isset($top['name'])) {
                                    self::$classTraitUseDocs[$top['name']][] = $tokens[$k]->text;
                                } elseif ($top['type'] === 'anon' && isset($top['line'])) {
                                    self::$anonymousTraitUseDocs[$normalizedFile][$top['line']][] = $tokens[$k]->text;
                                }

                                break;
                            }
                            if ($tokens[$k]->id !== T_WHITESPACE) {
                                break;
                            }
                        }

                        continue;
                    }

                    $useStatement = '';
                    $isGroupUse = false;

                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($tokens[$j]->text === ';') {
                            $i = $j;

                            break;
                        }
                        if ($tokens[$j]->text === '{') {
                            $isGroupUse = true;
                            $prefix = trim($useStatement);
                            $groupContent = '';
                            for ($g = $j + 1; $g < $count; $g++) {
                                if ($tokens[$g]->text === '}') {
                                    $i = $g;

                                    break;
                                }
                                if ($tokens[$g]->id !== T_COMMENT && $tokens[$g]->id !== T_DOC_COMMENT) {
                                    $groupContent .= $tokens[$g]->text;
                                }
                            }

                            $isFunctionGroup = false;
                            $cleanPrefix = $prefix;
                            if (preg_match('/^function\s+(.+)$/i', $prefix, $pMatch) === 1) {
                                $isFunctionGroup = true;
                                $cleanPrefix = trim($pMatch[1]);
                            }

                            if (preg_match('/^const\s+/i', $prefix) !== 1) {
                                foreach (explode(',', $groupContent) as $part) {
                                    $part = trim($part);
                                    if ($part === '' || preg_match('/^const\s+/i', $part) === 1) {
                                        continue;
                                    }
                                    $isFuncPart = $isFunctionGroup;
                                    if (preg_match('/^function\s+(.+)$/i', $part, $partMatch) === 1) {
                                        $isFuncPart = true;
                                        $part = trim($partMatch[1]);
                                    }
                                    if (preg_match('/^([a-zA-Z0-9_\\\\]+)(?:\s+as\s+([a-zA-Z0-9_]+))?$/i', $part, $m) === 1) {
                                        $fqcn = ltrim(rtrim($cleanPrefix, '\\') . '\\' . trim($m[1]), '\\');
                                        $alias = $m[2] ?? basename(str_replace('\\', '/', $fqcn));
                                        if ($isFuncPart) {
                                            $funcImports[$alias] = $fqcn;
                                            $allFuncImports[$alias] = $fqcn;
                                        } else {
                                            $imports[$alias] = $fqcn;
                                            $allImports[$alias] = $fqcn;
                                        }
                                    }
                                }
                            }

                            break;
                        }
                        if ($tokens[$j]->id !== T_COMMENT && $tokens[$j]->id !== T_DOC_COMMENT) {
                            $useStatement .= $tokens[$j]->text;
                        }
                    }

                    if ($isGroupUse) {
                        continue;
                    }

                    $trimmedUse = trim($useStatement);
                    if ($trimmedUse === '' || preg_match('/^const\s+/i', $trimmedUse) === 1) {
                        continue;
                    }

                    if (preg_match('/^function\s+(.+)$/i', $trimmedUse, $fnUseMatch) === 1) {
                        $fnUseBody = trim($fnUseMatch[1]);
                        foreach (explode(',', $fnUseBody) as $part) {
                            $part = trim($part);
                            if ($part !== '' && preg_match('/^([a-zA-Z0-9_\\\\]+)(?:\s+as\s+([a-zA-Z0-9_]+))?$/i', $part, $m) === 1) {
                                $fqfn = ltrim(trim($m[1]), '\\');
                                $alias = $m[2] ?? basename(str_replace('\\', '/', $fqfn));
                                $funcImports[$alias] = $fqfn;
                                $allFuncImports[$alias] = $fqfn;
                            }
                        }

                        continue;
                    }

                    if (str_contains($trimmedUse, ',')) {
                        foreach (explode(',', $trimmedUse) as $part) {
                            $part = trim($part);
                            if ($part === '' || preg_match('/^(?:function|const)\s+/i', $part) === 1) {
                                continue;
                            }
                            if (preg_match('/^([a-zA-Z0-9_\\\\]+)(?:\s+as\s+([a-zA-Z0-9_]+))?$/i', $part, $m) === 1) {
                                $fqcn = ltrim(trim($m[1]), '\\');
                                $alias = $m[2] ?? basename(str_replace('\\', '/', $fqcn));
                                $imports[$alias] = $fqcn;
                                $allImports[$alias] = $fqcn;
                            }
                        }
                    } elseif (preg_match('/^([a-zA-Z0-9_\\\\]+)(?:\s+as\s+([a-zA-Z0-9_]+))?$/i', $trimmedUse, $m) === 1) {
                        $fqcn = ltrim(trim($m[1]), '\\');
                        $alias = $m[2] ?? basename(str_replace('\\', '/', $fqcn));
                        $imports[$alias] = $fqcn;
                        $allImports[$alias] = $fqcn;
                    }
                }
            }

            $namespaceImports[$namespace] = $imports;
            $namespaceFuncImports[$namespace] = $funcImports;
            if ($hasSeenNamespace) {
                $lastTokenLine = $count > 0 ? $tokens[$count - 1]->line : $currentNsStartLine;
                $namespaceRanges[] = [
                    'start' => $currentNsStartLine,
                    'end' => max($currentNsStartLine, $lastTokenLine),
                    'ns' => $namespace,
                ];
            }

            self::$fileNamespaceUseImports[$normalizedFile] = $namespaceImports;
            self::$fileNamespaceFunctionImports[$normalizedFile] = $namespaceFuncImports;
            if ($namespaceRanges !== []) {
                self::$fileNamespaceRanges[$normalizedFile] = $namespaceRanges;
            }
            self::$fileUseImports[$normalizedFile] = $allImports;
            self::$fileFunctionImports[$normalizedFile] = $allFuncImports;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            self::$fileUseImports[$normalizedFile] = [];
            self::$fileNamespaceUseImports[$normalizedFile] = [];
            self::$fileFunctionImports[$normalizedFile] = [];
            self::$fileNamespaceFunctionImports[$normalizedFile] = [];
            unset(self::$fileNamespaceRanges[$normalizedFile]);
        }
    }
}
