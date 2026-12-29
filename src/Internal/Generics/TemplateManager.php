<?php

declare(strict_types=1);

namespace TypePHP\Internal\Generics;

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFloatNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstFetchNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeUnsealedTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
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
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Checker\GeneratorChecker;
use TypePHP\Internal\Checker\MemberAssignChecker;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Diagnostic\ErrorFactory;
use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Docblock\BoundedAliasTypeNode;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Docblock\InvalidGenericAliasBoundTypeNode;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\StubManager;
use WeakMap;

/**
 * Manages reified generic template bindings for object instances (via WeakMap)
 * and active function/method call stack frames, along with variance and inheritance resolution.
 *
 * Performance & Mechanical Sympathy Architecture:
 * Generic binding and variance checks run frequently across constructor, parameter, property,
 * and return boundaries. This class minimizes allocations and reflection overhead via:
 *
 * - GC-safe `WeakMap` instance storage (`$instanceTemplateBindings`, `$fallbackBoundTemplates`)
 *   paired with flat O(1) top call frames (`$topCallFrame`, `$topCallThis`) that avoid nested
 *   stack operations on non-recursive calls.
 * - Pre-compiled binding plans (`$compiledNodeBindPlanCache`, `$compiledRelativeNodeBindPlanCache`,
 *   `$compiledBindPlanBySigCache`, `$compiledUnionMembersCache`) and `WeakMap`-memoized
 *   `key-of`/`value-of` expansions (`$expandedKeyOrValueOfCache`) so repeated checks verify
 *   existing bindings via inline identity/name fast paths without re-running reflection or
 *   re-checking static upper bounds.
 * - Pre-computed O(1) subtype hash matrices (`SCALAR_SUBTYPES`, `COLLECTION_SUBTYPES`,
 *   `INT_SUPERTYPES`, `STRING_SUPERTYPES`) and cached singleton primitive AST nodes
 *   (`$intNode`, `$stringNode`, `$floatNode`, `$boolNode`, `$classNodeCache`) to avoid
 *   per-call `TypeNode` allocations.
 * - Negative and hierarchy memoization (`$noInheritedBindingsClasses`, `$realTypeSymbolCache`,
 *   `$subclassCache`, `$propagationPlanCache`, `$propagatedBindingsCache`) to keep repeated
 *   object/class lookups allocation-free.
 *
 * Contributor note: Preserve singleton AST node reuse and flat fast paths in `bindInstanceFromNode()`,
 * `checkVariance()`, and `getInstanceBindingsFast()` to avoid regressions in generic-heavy codebases.
 *
 * @internal
 */
final class TemplateManager
{
    /**
     * WeakMap storing generic template bindings per object instance.
     *
     * @var WeakMap<object, array<string, TypeNode>>|null
     */
    public static ?WeakMap $instanceTemplateBindings = null;

    /**
     * Tracks template names per instance whose current binding came from an implicit default/bound fallback
     * rather than an explicit specialization or concrete argument inference.
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    public static ?WeakMap $fallbackBoundTemplates = null;

    /**
     * Tracks class names that have at least one instance with fallback-bound templates.
     *
     * @var array<string, true>
     */
    public static array $fallbackBoundClasses = [];

    /**
     * Memoized expansions of key-of<...> and value-of<...> GenericTypeNodes.
     *
     * @var WeakMap<GenericTypeNode, TypeNode|false>|null
     */
    private static ?WeakMap $expandedKeyOrValueOfCache = null;

    /**
     * Call stack frames storing template bindings per function or method call.
     *
     * @var array<string, list<array<string, TypeNode>>>
     */
    private static array $callStackBindings = [];

    /**
     * Cache for resolved hierarchy templates and variances per class name.
     *
     * @var array<string, array{0: array<string, TemplateTagValueNode>, 1: array<string, string>}>
     */
    private static array $classHierarchyTemplatesCache = [];

    /**
     * Cache for declared template variance lists per class name (positional, as consumed by variance checks).
     *
     * @var array<string, list<string>>
     */
    private static array $declaredVarianceListCache = [];

    /**
     * Cache for usable declared template defaults per class name.
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $classTemplateDefaultsCache = [];

    /**
     * Cache for declared template variances per class name.
     *
     * @var array<string, array<string, string>>
     */
    private static array $templateVariancesCache = [];

    /**
     * Cache for inherited template bindings per class name.
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $classInheritedBindingsCache = [];

    /**
     * Cache for inherited template names whose class-level binding came from a template bound/default fallback:
     * [$className][$templateName] => true.
     *
     * @var array<string, array<string, true>>
     */
    private static array $classInheritedFallbackKeysCache = [];

    /**
     * In-memory 2D cache for subclass hierarchy (is_a) lookups: [$sub][$super] => bool.
     *
     * @var array<string, array<string, bool>>
     */
    private static array $subclassCache = [];

    /**
     * In-memory cache for real type symbol verification (class/interface/trait/enum existence).
     *
     * @var array<string, bool>
     */
    private static array $realTypeSymbolCache = [];

    /**
     * Temporary storage for the top-most original object instance being cloned.
     */
    public static ?object $pendingCloneSource = null;

    /**
     * Stack of active clone source objects supporting nested clones inside __clone().
     *
     * @var list<object>
     */
    private static array $pendingCloneStack = [];

    /**
     * Fast boolean flag indicating whether any pending constructor generic instantiations are active.
     */
    public static bool $hasPendingInstantiations = false;

    /**
     * Memoizes call contexts whose declared template defaults satisfied their upper bounds.
     *
     * @var array<string, true>
     */
    private static array $validatedTemplateDefaultsCache = [];

    /**
     * Fast O(1) hashmap for recognized key template names.
     *
     * @var array<string, true>
     */
    private const KEY_TEMPLATE_NAMES = [
        'tkey' => true,
        'key' => true,
        'k' => true,
    ];

    /**
     * Fast O(1) hashmap for class context self-referencing keywords.
     *
     * @var array<string, true>
     */
    private const CONTEXT_SELF_REFERENCES = [
        'self' => true,
        'static' => true,
        '$this' => true,
    ];

    /**
     * O(1) direct hash-table matrix for scalar subtype relationships.
     *
     * @var array<string, array<string, bool>>
     */
    private const SCALAR_SUBTYPES = [
        'int' => [
            'int' => true,
            'integer' => true,
            'positive-int' => true,
            'negative-int' => true,
            'non-positive-int' => true,
            'non-negative-int' => true,
            'non-zero-int' => true,
            'unsigned-int' => true,
        ],
        'integer' => [
            'int' => true,
            'integer' => true,
            'positive-int' => true,
            'negative-int' => true,
            'non-positive-int' => true,
            'non-negative-int' => true,
            'non-zero-int' => true,
            'unsigned-int' => true,
        ],
        'string' => [
            'string' => true,
            'non-empty-string' => true,
            'numeric-string' => true,
            'lowercase-string' => true,
            'non-empty-lowercase-string' => true,
            'uppercase-string' => true,
            'non-empty-uppercase-string' => true,
            'class-string' => true,
            'interface-string' => true,
            'trait-string' => true,
            'enum-string' => true,
            'callable-string' => true,
            'literal-string' => true,
            'truthy-string' => true,
            'non-falsy-string' => true,
        ],
        'float' => [
            'float' => true,
            'double' => true,
            'positive-float' => true,
            'negative-float' => true,
            'non-positive-float' => true,
            'non-negative-float' => true,
            'non-zero-float' => true,
            'finite-float' => true,
        ],
        'double' => [
            'float' => true,
            'double' => true,
            'positive-float' => true,
            'negative-float' => true,
            'non-positive-float' => true,
            'non-negative-float' => true,
            'non-zero-float' => true,
            'finite-float' => true,
        ],
        'bool' => [
            'bool' => true,
            'boolean' => true,
            'true' => true,
            'false' => true,
        ],
        'boolean' => [
            'bool' => true,
            'boolean' => true,
            'true' => true,
            'false' => true,
        ],
        'class-string' => [
            'class-string' => true,
            'enum-string' => true,
        ],
        'array-key' => [
            'array-key' => true,
            'int' => true,
            'integer' => true,
            'positive-int' => true,
            'negative-int' => true,
            'non-positive-int' => true,
            'non-negative-int' => true,
            'non-zero-int' => true,
            'unsigned-int' => true,
            'string' => true,
            'non-empty-string' => true,
            'numeric-string' => true,
            'lowercase-string' => true,
            'non-empty-lowercase-string' => true,
            'uppercase-string' => true,
            'non-empty-uppercase-string' => true,
            'class-string' => true,
            'interface-string' => true,
            'trait-string' => true,
            'enum-string' => true,
            'callable-string' => true,
            'literal-string' => true,
            'truthy-string' => true,
            'non-falsy-string' => true,
        ],
        'numeric' => [
            'numeric' => true,
            'number' => true,
            'int' => true,
            'integer' => true,
            'float' => true,
            'double' => true,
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
            'numeric-string' => true,
        ],
        'number' => [
            'numeric' => true,
            'number' => true,
            'int' => true,
            'integer' => true,
            'float' => true,
            'double' => true,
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
            'numeric-string' => true,
        ],
        'scalar' => [
            'scalar' => true,
            'int' => true,
            'integer' => true,
            'string' => true,
            'float' => true,
            'double' => true,
            'bool' => true,
            'boolean' => true,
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
            'non-empty-string' => true,
            'numeric-string' => true,
            'lowercase-string' => true,
            'non-empty-lowercase-string' => true,
            'uppercase-string' => true,
            'non-empty-uppercase-string' => true,
            'class-string' => true,
            'interface-string' => true,
            'trait-string' => true,
            'enum-string' => true,
            'callable-string' => true,
            'literal-string' => true,
            'truthy-string' => true,
            'non-falsy-string' => true,
            'true' => true,
            'false' => true,
        ],
    ];

    /**
     * O(1) hashmap for collection and iterable subtype relationships.
     *
     * @var array<string, array<string, bool>>
     */
    private const COLLECTION_SUBTYPES = [
        'array' => [
            'array' => true,
            'list' => true,
            'non-empty-array' => true,
            'non-empty-list' => true,
            'class-string-map' => true,
        ],
        'list' => [
            'list' => true,
            'non-empty-list' => true,
        ],
        'iterable' => [
            'iterable' => true,
            'array' => true,
            'list' => true,
            'non-empty-array' => true,
            'non-empty-list' => true,
            'traversable' => true,
            'class-string-map' => true,
        ],
        'traversable' => [
            'traversable' => true,
        ],
        'class-string-map' => [
            'class-string-map' => true,
        ],
    ];

    /**
     * O(1) lookup set for valid supertypes of integer ranges and numeric literals.
     *
     * @var array<string, bool>
     */
    private const INT_SUPERTYPES = [
        'int' => true,
        'integer' => true,
        'array-key' => true,
        'numeric' => true,
        'number' => true,
        'scalar' => true,
    ];

    /**
     * O(1) lookup set for valid supertypes of float ranges.
     *
     * @var array<string, bool>
     */
    private const FLOAT_SUPERTYPES = [
        'float' => true,
        'double' => true,
        'numeric' => true,
        'number' => true,
        'scalar' => true,
    ];

    /**
     * O(1) lookup set for valid supertypes of string literals and class-string<T>.
     *
     * @var array<string, bool>
     */
    private const STRING_SUPERTYPES = [
        'string' => true,
        'array-key' => true,
        'scalar' => true,
    ];

    public static ?IdentifierTypeNode $intNode = null;

    public static ?IdentifierTypeNode $stringNode = null;

    public static ?IdentifierTypeNode $floatNode = null;

    public static ?IdentifierTypeNode $boolNode = null;

    private static ?IdentifierTypeNode $listNode = null;

    private static ?IdentifierTypeNode $arrayNode = null;

    private static ?IdentifierTypeNode $nullNode = null;

    private static ?IdentifierTypeNode $mixedNode = null;

    /**
     * @var array<string, IdentifierTypeNode>
     */
    public static array $classNodeCache = [];

    /**
     * In-memory cache for declared method templates per function.
     *
     * @var array<string, array<string, TemplateTagValueNode>>
     */
    private static array $methodTemplatesCache = [];

    /**
     * In-memory cache for isMethodTemplate checks per function and template name: [$function][$templateName] => bool.
     *
     * @var array<string, array<string, bool>>
     */
    private static array $isMethodTemplateCache = [];

    /**
     * 2D Cache for whether a template is F-bounded (recursive self-bound):
     * [$context][$templateName] => bool
     *
     * @var array<string, array<string, bool>>
     */
    private static array $isFBoundCache = [];

    /**
     * Stack storing pending generic instantiations for constructors.
     *
     * @var list<array{typeString: string, file: string, targetClass: string, consumed: bool}>
     */
    private static array $pendingInstantiations = [];

    /**
     * Fast boolean flag indicating whether any pending call-site @template-bind entries are active.
     */
    public static bool $hasPendingTemplateBinds = false;

    /**
     * Stack storing pending explicit call-site @template-bind specifications.
     *
     * @var list<array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target: ?string, consumed: bool}>
     */
    private static array $pendingTemplateBinds = [];

    /**
     * Memoized generic argument projections from a subtype onto an ancestor class/interface:
     * [$subClass][$targetAncestor] => list<TypeNode>|false (expressed in $subClass's template names).
     *
     * @var array<string, array<string, list<TypeNode>|false>>
     */
    private static array $genericProjectionCache = [];

    /**
     * Tracks template names explicitly locked via @template-bind in the active top call frame,
     * preventing implicit widening in ParamChecker::tryWidenTemplate().
     *
     * @var array<string, array<string, true>>
     */
    public static array $topCallLockedTemplates = [];

    /**
     * Stack of locked template maps parallel to $callStackBindings for recursive calls.
     *
     * @var array<string, list<array<string, true>>>
     */
    private static array $callStackLockedTemplates = [];

    /**
     * Memoized parsed and caller-resolved `@template-bind` argument lists.
     *
     * @var array<string, array<string, array<string, array<string, list<?TypeNode>>>>>
     */
    private static array $parsedTemplateBindArgsCache = [];

    /**
     * Tracks template names per instance bound via explicit type annotations (not coarse value inference).
     *
     * @var WeakMap<object, array<string, true>>|null
     */
    private static ?WeakMap $explicitBoundTemplates = null;

    /**
     * Stack tracking in-progress variance checks to prevent infinite recursion on self-referential/F-bound cycles.
     *
     * @var array<string, bool>
     */
    private static array $varianceCycleStack = [];

    /**
     * Cache for declared class template names directly on a class (excluding parent interfaces).
     *
     * @var array<string, list<string>>
     */
    private static array $declaredClassTemplateNamesCache = [];

    /**
     * Cache for raw (unsubstituted) inherited template mappings per class name:
     * [$className] => array<string, TypeNode>.
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $classInheritedRawMappingsCache = [];

    /**
     * WeakMap tracking instances whose template bindings were inferred from an unconsumed Generator's static docblock.
     *
     * @var WeakMap<object, bool>|null
     */
    private static ?WeakMap $generatorInferredInstances = null;

    /**
     * Tracks active function call frames where template bindings were inferred from a Generator.
     *
     * @var array<string, bool>
     */
    public static array $generatorInferredCallFrames = [];

    /**
     * Call stack frames storing $this objects per function or method call.
     *
     * @var array<string, list<?object>>
     */
    private static array $callStackThis = [];

    /**
     * Cycle-guarded tracker for property binding propagation.
     *
     * @var array<int, bool>
     */
    private static array $propagationStack = [];

    /**
     * Per-class propagation plan: non-static properties whose declared type is generic.
     * Holds reusable ReflectionProperty descriptors so propagation allocates nothing per instance.
     *
     * @var array<string, list<array{prop: \ReflectionProperty, type: GenericTypeNode, hasHooks: bool, identityClass: ?string, identityTemplateNames: list<string>}>>
     */
    private static array $propagationPlanCache = [];

    /**
     * Cached verification of whether a concrete property class maps an interface/parent
     * declaration's template parameters 1:1 with identical names and no concrete inherited overrides:
     * [$concreteClass][$declaredClass] => bool.
     *
     * @var array<string, array<string, bool>>
     */
    private static array $identityPropClassCache = [];

    /**
     * Canonical pooled 2-template binding arrays keyed by [$k0][$v0Name][$k1][$v1Name].
     *
     * @var array<string, array<string, array<string, array<string, array<string, IdentifierTypeNode>>>>>
     */
    private static array $pooledBindings2 = [];

    /**
     * Cached template metadata for markFallbackReturnBindings keyed by resolved class name:
     * [$lookupClass] => array{0: list<string>, 1: bool} ([templateNames, firstIsKeyFor2]).
     *
     * @var array<string, array{0: list<string>, 1: bool}>
     */
    private static array $fallbackReturnTemplateMetaCache = [];

    /**
     * Cached resolution of raw return type class names in markFallbackReturnBindings:
     * [$rawClass] => resolved class name or '' when the runtime instance class must be used.
     *
     * @var array<string, string>
     */
    private static array $fallbackReturnLookupClassCache = [];

    /**
     * Fast O(1) cache of class names with empty propagation plans.
     *
     * @var array<string, true>
     */
    private static array $noPropagationClasses = [];

    /**
     * Compiled binding plan cache per non-relative GenericTypeNode.
     *
     * @var WeakMap<GenericTypeNode, array{isRelative: true}|array{
     *     isRelative: false,
     *     skip: bool,
     *     className: string,
     *     templates: array<string, TemplateTagValueNode>,
     *     classVariances: array<string, string>,
     *     templateList: list<TemplateTagValueNode>,
     *     normalizedTypeArgs: array<TypeNode>,
     *     hasPropagation: bool,
     *     allStaticValid: bool,
     *     staticBindings: ?array<string, TypeNode>,
     *     fastKind: int,
     *     k0: string,
     *     e0: string,
     *     k1: string,
     *     e1: string,
     *     items: list<array{
     *         index: int,
     *         name: string,
     *         expected: TypeNode,
     *         identName: ?string,
     *         usageVariance: string,
     *         isWildcardOrMixed: bool,
     *         symbolValid: bool,
     *         boundSatisfied: bool,
     *         unionNames: ?array<string, true>
     *     }>
     * }>|null
     */
    private static ?WeakMap $compiledNodeBindPlanCache = null;

    /**
     * Compiled binding plan cache per relative GenericTypeNode (self/static/$this) keyed by runtime class name.
     *
     * @var WeakMap<GenericTypeNode, array<string, array{
     *     isRelative: false,
     *     skip: bool,
     *     className: string,
     *     templates: array<string, TemplateTagValueNode>,
     *     classVariances: array<string, string>,
     *     templateList: list<TemplateTagValueNode>,
     *     normalizedTypeArgs: array<TypeNode>,
     *     hasPropagation: bool,
     *     allStaticValid: bool,
     *     staticBindings: ?array<string, TypeNode>,
     *     fastKind: int,
     *     k0: string,
     *     e0: string,
     *     k1: string,
     *     e1: string,
     *     items: list<array{
     *         index: int,
     *         name: string,
     *         expected: TypeNode,
     *         identName: ?string,
     *         usageVariance: string,
     *         isWildcardOrMixed: bool,
     *         symbolValid: bool,
     *         boundSatisfied: bool,
     *         unionNames: ?array<string, true>
     *     }>
     * }>>|null
     */
    private static ?WeakMap $compiledRelativeNodeBindPlanCache = null;

    /**
     * @var WeakMap<UnionTypeNode, array{names: array<string, true>, hasObject: bool}>|null
     */
    private static ?WeakMap $compiledUnionMembersCache = null;

    /**
     * Fast O(1) cache of class names known to have zero inherited generic bindings or raw mappings.
     *
     * @var array<string, true>
     */
    private static array $noInheritedBindingsClasses = [];

    /**
     * @var WeakMap<object, array{bindings: array<string, TypeNode>, propIds: list<int>}>|null
     */
    private static ?WeakMap $propagatedBindingsCache = null;

    /**
     * WeakMap tracking instances whose template bindings were widened during clone inside an active widening method.
     *
     * @var WeakMap<object, bool>|null
     */
    private static ?WeakMap $cloneWidenedInstances = null;

    /**
     * @var array<class-string<object>, \ReflectionClass<object>>
     */
    private static array $refClassCache = [];

    /**
     * Secondary string-keyed binding plan cache for freshly substituted GenericTypeNode instances:
     * [$className][$nodeString] => compiled plan.
     *
     * @var array<string, array<string, array{
     *     isRelative: false,
     *     skip: bool,
     *     className: string,
     *     templates: array<string, TemplateTagValueNode>,
     *     classVariances: array<string, string>,
     *     templateList: list<TemplateTagValueNode>,
     *     normalizedTypeArgs: array<TypeNode>,
     *     hasPropagation: bool,
     *     allStaticValid: bool,
     *     staticBindings: ?array<string, TypeNode>,
     *     fastKind: int,
     *     k0: string,
     *     e0: string,
     *     k1: string,
     *     e1: string,
     *     items: list<array{
     *         index: int,
     *         name: string,
     *         expected: TypeNode,
     *         identName: ?string,
     *         usageVariance: string,
     *         isWildcardOrMixed: bool,
     *         symbolValid: bool,
     *         boundSatisfied: bool,
     *         unionNames: ?array<string, true>
     *     }>
     * }>>
     */
    private static array $compiledBindPlanBySigCache = [];

    /**
     * Memoized substituted GenericTypeNode for property binding propagation:
     * [$className][$propIndex][$bindingsSig] => ?GenericTypeNode.
     *
     * @var array<string, array<int, array<string, ?GenericTypeNode>>>
     */
    private static array $propagatedPropTypeCache = [];

    /**
     * Cache of properties whose @var type references a given template name:
     * [$className][$templateName] => list<array{prop: \ReflectionProperty, type: TypeNode}>
     *
     * @var array<string, array<string, list<array{prop: \ReflectionProperty, type: TypeNode}>>>
     */
    private static array $templatePropertyPlanCache = [];

    /**
     * WeakMap caching verified (templateName, expectedTypeString) pairs for shallow 'list'/'array' instances.
     *
     * @var WeakMap<object, array<string, array<string, bool>>>|null
     */
    private static ?WeakMap $verifiedShallowRefinements = null;

    /**
     * Direct O(1) active top call frame per function (eliminates nested stack access on non-recursive calls).
     *
     * @var array<string, array<string, TypeNode>>
     */
    public static array $topCallFrame = [];

    /**
     * Sequential execution order of active function call frames on the stack.
     *
     * @var list<string>
     */
    public static array $activeCallOrder = [];

    /**
     * Direct O(1) active $this object per function.
     *
     * @var array<string, ?object>
     */
    public static array $topCallThis = [];

    /**
     * Cache for parsed and file-resolved TypeNodes in bindInstance():
     * [$file][$typeString] => TypeNode|false.
     *
     * @var array<string, array<string, TypeNode|false>>
     */
    private static array $parsedBindInstanceTypeCache = [];

    /**
     * Cache for extractSingleGenericTypeString():
     * [$typeString] => array{0: string, 1: string}|false.
     *
     * @var array<string, array{0: string, 1: string}|false>
     */
    private static array $singleGenericExtractCache = [];

    /**
     * Tracks instances whose inherited template mappings have already been resolved for their current bindings.
     * Invalidated automatically whenever $instanceTemplateBindings[$instance] changes.
     *
     * @var WeakMap<object, true>|null
     */
    private static ?WeakMap $inheritedResolvedForInstance = null;

    /**
     * Memoized static class-level bindings (inherited + template defaults) per class name.
     *
     * @var array<string, array<string, TypeNode>>
     */
    private static array $classStaticBindingsCache = [];

    /**
     * When true (during entry validation of a by-reference parameter without an explicit @param-out),
     * generic object bindings enforce strict invariance (except wildcard bivariance '*').
     */
    public static bool $forceInvariantBinding = false;

    /**
     * Resets all static generic template bindings, call stack frames, and method template caches.
     */
    public static function reset(): void
    {
        self::$forceInvariantBinding = false;
        self::$topCallFrame = [];
        self::$topCallThis = [];
        self::$propagatedBindingsCache = null;
        self::$cloneWidenedInstances = null;
        self::$refClassCache = [];
        self::$instanceTemplateBindings = null;
        self::$parsedBindInstanceTypeCache = [];
        self::$singleGenericExtractCache = [];
        self::$inheritedResolvedForInstance = null;
        self::$classStaticBindingsCache = [];
        MemberAssignChecker::$fastObjectContractCache = null;
        GeneratorChecker::$fastObjectYieldCache = null;
        self::$callStackBindings = [];
        self::$activeCallOrder = [];
        self::$classHierarchyTemplatesCache = [];
        self::$declaredVarianceListCache = [];
        self::$classTemplateDefaultsCache = [];
        self::$templateVariancesCache = [];
        self::$classInheritedBindingsCache = [];
        self::$classInheritedFallbackKeysCache = [];
        self::$classInheritedRawMappingsCache = [];
        self::$subclassCache = [];
        self::$realTypeSymbolCache = [];
        self::$pendingCloneSource = null;
        self::$pendingCloneStack = [];
        self::$hasPendingInstantiations = false;
        self::$methodTemplatesCache = [];
        self::$isMethodTemplateCache = [];
        self::$isFBoundCache = [];
        self::$pendingInstantiations = [];
        self::$varianceCycleStack = [];
        self::$declaredClassTemplateNamesCache = [];
        self::$generatorInferredInstances = null;
        self::$generatorInferredCallFrames = [];
        self::$callStackThis = [];
        self::$propagationStack = [];
        self::$propagationPlanCache = [];
        self::$identityPropClassCache = [];
        self::$pooledBindings2 = [];
        self::$fallbackReturnTemplateMetaCache = [];
        self::$fallbackReturnLookupClassCache = [];
        self::$noPropagationClasses = [];
        self::$compiledNodeBindPlanCache = null;
        self::$compiledRelativeNodeBindPlanCache = null;
        self::$compiledUnionMembersCache = null;
        self::$noInheritedBindingsClasses = [];
        self::$templatePropertyPlanCache = [];
        self::$verifiedShallowRefinements = null;
        self::$compiledBindPlanBySigCache = [];
        self::$propagatedPropTypeCache = [];
        self::$fallbackBoundTemplates = null;
        self::$fallbackBoundClasses = [];
        self::$expandedKeyOrValueOfCache = null;
        self::$hasPendingTemplateBinds = false;
        self::$pendingTemplateBinds = [];
        self::$topCallLockedTemplates = [];
        self::$callStackLockedTemplates = [];
        self::$parsedTemplateBindArgsCache = [];
        self::$explicitBoundTemplates = null;
        self::$genericProjectionCache = [];
        self::$validatedTemplateDefaultsCache = [];
    }

    public static function pushPendingCloneSource(object $original): void
    {
        self::$pendingCloneStack[] = $original;
        self::$pendingCloneSource = $original;
    }

    public static function popPendingCloneSource(): ?object
    {
        $popped = array_pop(self::$pendingCloneStack);
        $count = \count(self::$pendingCloneStack);
        self::$pendingCloneSource = $count > 0 ? self::$pendingCloneStack[$count - 1] : null;

        return $popped;
    }

    private static function invalidateInstanceCaches(object $instance): void
    {
        if (MemberAssignChecker::$fastObjectContractCache !== null) {
            unset(MemberAssignChecker::$fastObjectContractCache[$instance]);
        }

        if (self::$inheritedResolvedForInstance !== null) {
            unset(self::$inheritedResolvedForInstance[$instance]);
        }

        if (GeneratorChecker::$fastObjectYieldCache !== null) {
            unset(GeneratorChecker::$fastObjectYieldCache[$instance]);
        }

        if (self::$propagatedBindingsCache !== null) {
            unset(self::$propagatedBindingsCache[$instance]);
        }
    }

    /**
     * Restores or clears instance template bindings in WeakMap.
     *
     * @param array<string, TypeNode> $bindings
     */
    public static function restoreInstanceBindings(object $instance, array $bindings): void
    {
        self::$instanceTemplateBindings ??= new WeakMap();

        if ($bindings === []) {
            unset(self::$instanceTemplateBindings[$instance]);

            if (self::$explicitBoundTemplates !== null) {
                unset(self::$explicitBoundTemplates[$instance]);
            }
        } else {
            self::$instanceTemplateBindings[$instance] = $bindings;
        }
        self::invalidateInstanceCaches($instance);
    }

    public static function isFallbackBound(object $instance, string $templateName): bool
    {
        return isset(self::$fallbackBoundClasses[$instance::class])
            && self::$fallbackBoundTemplates !== null
            && isset(self::$fallbackBoundTemplates[$instance][$templateName]);
    }

    public static function markFallbackBound(object $instance, string $templateName): void
    {
        self::$fallbackBoundTemplates ??= new WeakMap();
        $map = self::$fallbackBoundTemplates[$instance] ?? [];
        $map[$templateName] = true;
        self::$fallbackBoundTemplates[$instance] = $map;
        self::$fallbackBoundClasses[$instance::class] = true;
        self::clearExplicitBound($instance, $templateName);
    }

    public static function clearFallbackBound(object $instance, string $templateName): void
    {
        if (! isset(self::$fallbackBoundClasses[$instance::class])) {
            return;
        }

        if (self::$fallbackBoundTemplates !== null && isset(self::$fallbackBoundTemplates[$instance][$templateName])) {
            $map = self::$fallbackBoundTemplates[$instance];
            unset($map[$templateName]);
            if ($map === []) {
                unset(self::$fallbackBoundTemplates[$instance]);
            } else {
                self::$fallbackBoundTemplates[$instance] = $map;
            }
        }
    }

    public static function markExplicitBound(object $instance, string $templateName): void
    {
        self::$explicitBoundTemplates ??= new WeakMap();
        $map = self::$explicitBoundTemplates[$instance] ?? [];
        $map[$templateName] = true;
        self::$explicitBoundTemplates[$instance] = $map;
    }

    public static function clearExplicitBound(object $instance, string $templateName): void
    {
        if (self::$explicitBoundTemplates !== null && isset(self::$explicitBoundTemplates[$instance][$templateName])) {
            $map = self::$explicitBoundTemplates[$instance];
            unset($map[$templateName]);
            if ($map === []) {
                unset(self::$explicitBoundTemplates[$instance]);
            } else {
                self::$explicitBoundTemplates[$instance] = $map;
            }
        }
    }

    public static function isExplicitlyBound(object $instance, string $templateName): bool
    {
        return self::$explicitBoundTemplates !== null
            && isset(self::$explicitBoundTemplates[$instance][$templateName]);
    }

    public static function pushPendingTemplateBind(
        string $typeArgsString,
        string $file = '',
        string $namespace = '',
        ?string $caller = null,
        ?object $callerThis = null,
        ?string $target = null
    ): void {
        self::$pendingTemplateBinds[] = [
            'typeArgsString' => $typeArgsString,
            'file' => $file,
            'namespace' => $namespace,
            'caller' => $caller,
            'callerThis' => $callerThis,
            'target' => $target !== null && $target !== '' ? ltrim($target, '\\') : null,
            'consumed' => false,
        ];
        self::$hasPendingTemplateBinds = true;
    }

    public static function popPendingTemplateBind(): void
    {
        array_pop(self::$pendingTemplateBinds);
        self::$hasPendingTemplateBinds = (self::$pendingTemplateBinds !== []);
    }

    /**
     * Pops the top pending bind and returns it if it was never consumed by an instrumented callee.
     *
     * @return array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target: ?string}|null
     */
    public static function popPendingTemplateBindAndReturnIfUnconsumed(): ?array
    {
        $popped = array_pop(self::$pendingTemplateBinds);
        self::$hasPendingTemplateBinds = (self::$pendingTemplateBinds !== []);

        if ($popped === null || $popped['consumed']) {
            return null;
        }

        return [
            'typeArgsString' => $popped['typeArgsString'],
            'file' => $popped['file'],
            'namespace' => $popped['namespace'],
            'caller' => $popped['caller'],
            'callerThis' => $popped['callerThis'],
            'target' => $popped['target'],
        ];
    }

    /**
     * Consumes the top pending call-site `@template-bind` entry only if it matches the entering callee.
     * Prevents inner calls (e.g. constructors inside a preloaded factory) from stealing an outer bind.
     *
     * @return array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target: ?string}|null
     */
    public static function consumePendingTemplateBindForTarget(string $effectiveFunction, string $rawFunction = ''): ?array
    {
        if (! self::$hasPendingTemplateBinds) {
            return null;
        }

        $lastIdx = \count(self::$pendingTemplateBinds) - 1;
        if ($lastIdx < 0 || self::$pendingTemplateBinds[$lastIdx]['consumed']) {
            return null;
        }

        $top = self::$pendingTemplateBinds[$lastIdx];
        $target = $top['target'];

        if ($target !== null) {
            $eff = ltrim($effectiveFunction, '\\');
            $raw = ltrim($rawFunction, '\\');
            $matched = strcasecmp($eff, $target) === 0
                || ($raw !== '' && strcasecmp($raw, $target) === 0);

            if (! $matched && ! str_contains($target, '::') && ! \function_exists($target)) {
                $slashPos = strrpos($target, '\\');
                if ($slashPos !== false) {
                    $globalFallback = substr($target, $slashPos + 1);
                    $matched = strcasecmp($eff, $globalFallback) === 0
                        || ($raw !== '' && strcasecmp($raw, $globalFallback) === 0);
                }
            }

            if (
                ! $matched
                && str_contains($target, '::')
                && (str_ends_with($eff, '::__call') || str_ends_with($eff, '::__callStatic'))
            ) {
                $targetClass = explode('::', $target, 2)[0];
                $effClass = explode('::', $eff, 2)[0];
                $matched = strcasecmp($targetClass, $effClass) === 0;
            }

            if (! $matched) {
                return null;
            }
        }

        self::$pendingTemplateBinds[$lastIdx]['consumed'] = true;

        return [
            'typeArgsString' => $top['typeArgsString'],
            'file' => $top['file'],
            'namespace' => $top['namespace'],
            'caller' => $top['caller'],
            'callerThis' => $top['callerThis'],
            'target' => $top['target'],
        ];
    }

    public static function lockCallTemplate(string $function, string $templateName): void
    {
        self::$topCallLockedTemplates[$function][$templateName] = true;
    }

    public static function isCallTemplateLocked(string $function, string $templateName): bool
    {
        return isset(self::$topCallLockedTemplates[$function][$templateName]);
    }

    /**
     * Parses and resolves a call-site `@template-bind <...>` argument list in the caller's context.
     * Wildcard `*` entries are returned as `null`.
     *
     * @param array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target?: ?string} $pending
     *
     * @return list<?TypeNode>
     */
    public static function resolvePendingTemplateBindArgs(array $pending): array
    {
        $raw = $pending['typeArgsString'];
        $file = $pending['file'];
        $ns = $pending['namespace'];
        $caller = $pending['caller'] ?? '';
        $callerThis = $pending['callerThis'];

        $isDynamic = str_contains($raw, 'static') || str_contains($raw, '$this');
        $callerHasTemplates = false;

        if ($caller !== '' && ! DocblockParser::isClosureKey($caller)) {
            $callerContract = DocblockParser::parse($caller);
            $callerHasTemplates = ($callerContract['allTemplates'] ?? []) !== [];
        }

        if (! $isDynamic && ! $callerHasTemplates && isset(self::$parsedTemplateBindArgsCache[$file][$ns][$caller][$raw])) {
            return self::$parsedTemplateBindArgsCache[$file][$ns][$caller][$raw];
        }

        try {
            $rawArgs = DocblockExtractor::parseTemplateBindArgs($raw);
            if ($rawArgs === []) {
                return [];
            }

            $callerAliases = [];
            $callerTemplates = [];
            $callerBound = [];
            $resolveContext = null;

            if ($caller !== '' && ! DocblockParser::isClosureKey($caller)) {
                $callerContract = DocblockParser::parse($caller);
                $callerAliases = $callerContract['aliases'] ?? [];
                $callerTemplates = $callerContract['allTemplates'] ?? [];
                if ($callerTemplates !== []) {
                    $callerBound = self::getBoundTemplates($caller, $callerThis, $callerTemplates);
                }
                $resolveContext = $caller;
            } elseif ($callerThis !== null) {
                $callerAliases = DocblockParser::parseClassAliases($callerThis::class);
                $callerTemplates = DocblockParser::parseClassTemplates($callerThis::class);
                if ($callerTemplates !== []) {
                    $callerBound = self::getInstanceBindingsFast($callerThis);
                }
                $resolveContext = $callerThis::class;
            }

            $resolvedArgs = [];
            foreach ($rawArgs as $argNode) {
                if ($argNode === null) {
                    $resolvedArgs[] = null;

                    continue;
                }

                if ($callerAliases !== []) {
                    $argNode = DocblockParser::substituteAliases($argNode, $callerAliases);
                }

                if ($callerBound !== [] || $callerTemplates !== []) {
                    $argNode = TemplateSubstitutor::substitute($argNode, $callerBound, $callerTemplates);
                }

                if ($resolveContext !== null) {
                    $argNode = SpecialTypeResolver::resolve($argNode, $resolveContext, $callerThis);
                }

                if ($file !== '') {
                    $argNode = SpecialTypeResolver::resolveForFile($argNode, $file, $ns !== '' ? $ns : null);
                }

                if (
                    $argNode instanceof GenericTypeNode
                    && \in_array(strtolower((string) $argNode->type), ['key-of', 'value-of'], true)
                ) {
                    $argNode = self::expandKeyOrValueOf($argNode) ?? $argNode;
                }

                if ($argNode instanceof BoundedAliasTypeNode) {
                    $argNode = $argNode->evaluateConstraints();
                }

                $resolvedArgs[] = $argNode;
            }

            if (! $isDynamic && ! $callerHasTemplates) {
                self::$parsedTemplateBindArgsCache[$file][$ns][$caller][$raw] = $resolvedArgs;
            }

            return $resolvedArgs;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return [];
        }
    }

    public static function getSingletonIdentifierNode(string $name): IdentifierTypeNode
    {
        return match ($name) {
            'int' => self::$intNode ??= new IdentifierTypeNode('int'),
            'string' => self::$stringNode ??= new IdentifierTypeNode('string'),
            'float' => self::$floatNode ??= new IdentifierTypeNode('float'),
            'bool' => self::$boolNode ??= new IdentifierTypeNode('bool'),
            'list' => self::$listNode ??= new IdentifierTypeNode('list'),
            'array' => self::$arrayNode ??= new IdentifierTypeNode('array'),
            'null' => self::$nullNode ??= new IdentifierTypeNode('null'),
            'mixed' => self::$mixedNode ??= new IdentifierTypeNode('mixed'),
            default => self::$classNodeCache[$name] ??= new IdentifierTypeNode($name),
        };
    }

    /**
     * Returns a canonical pooled 2-template binding array so identical generic bindings
     * share a single zend_array pointer and compare equal in O(1) via `===`.
     *
     * @return array<string, IdentifierTypeNode>
     */
    public static function getPooledBindings2(
        string $k0,
        IdentifierTypeNode $v0,
        string $k1,
        IdentifierTypeNode $v1
    ): array {
        return self::$pooledBindings2[$k0][$v0->name][$k1][$v1->name] ??= [
            $k0 => $v0,
            $k1 => $v1,
        ];
    }

    /**
     * Returns template names on an instance whose bindings came from unbound template fallbacks.
     *
     * @return array<string, true>
     */
    public static function getFallbackBoundTemplates(object $instance): array
    {
        return self::$fallbackBoundTemplates !== null
            ? (self::$fallbackBoundTemplates[$instance] ?? [])
            : [];
    }

    /**
     * Returns only concretely bound (non-fallback) template bindings currently attached to an instance.
     *
     * @return array<string, TypeNode>
     */
    public static function getConcreteInstanceBindings(object $instance): array
    {
        if (self::$instanceTemplateBindings === null || ! isset(self::$instanceTemplateBindings[$instance])) {
            return [];
        }

        $bindings = self::$instanceTemplateBindings[$instance];
        $fallbacks = self::$fallbackBoundTemplates[$instance] ?? [];

        return $fallbacks !== [] ? array_diff_key($bindings, $fallbacks) : $bindings;
    }

    /**
     * Marks newly bound template slots on an instance as fallback-derived when populated from
     * unbound template parameters in a return contract.
     *
     * @param array<int, true> $fallbackArgIndices
     * @param array<string, TypeNode> $preExistingBindings
     */
    public static function markFallbackReturnBindings(
        object $instance,
        GenericTypeNode $returnNode,
        array $fallbackArgIndices,
        int $preSubArgCount,
        array $preExistingBindings
    ): void {
        if ($preSubArgCount !== -1 && $fallbackArgIndices === []) {
            return;
        }

        try {
            $targetClass = $returnNode->type instanceof IdentifierTypeNode ? $returnNode->type->name : (string) $returnNode->type;
            $cachedLookup = self::$fallbackReturnLookupClassCache[$targetClass] ?? null;
            if ($cachedLookup === null) {
                $cachedLookup = (
                    ! isset(self::CONTEXT_SELF_REFERENCES[strtolower($targetClass)])
                    && ClassNameValidator::isValid($targetClass)
                    && self::isRealTypeSymbol($targetClass)
                ) ? $targetClass : '';
                self::$fallbackReturnLookupClassCache[$targetClass] = $cachedLookup;
            }

            $lookupClass = $cachedLookup !== '' ? $cachedLookup : $instance::class;
            $meta = self::$fallbackReturnTemplateMetaCache[$lookupClass] ?? null;
            if ($meta === null) {
                [$templates] = self::hierarchyTemplatesForClass($lookupClass);
                if ($templates === []) {
                    self::$fallbackReturnTemplateMetaCache[$lookupClass] = [[], false];

                    return;
                }

                $templateList = array_values($templates);
                $names = [];
                foreach ($templateList as $tag) {
                    $names[] = $tag->name;
                }

                $firstIsKeyFor2 = false;
                if (\count($templateList) === 2) {
                    $firstTemplate = $templateList[0];
                    $firstBound = $firstTemplate->bound !== null ? strtolower((string) $firstTemplate->bound) : '';
                    $firstIsKeyFor2 = $firstBound === 'array-key' || isset(self::KEY_TEMPLATE_NAMES[strtolower($firstTemplate->name)]);
                }

                $meta = [$names, $firstIsKeyFor2];
                self::$fallbackReturnTemplateMetaCache[$lookupClass] = $meta;
            }

            $templateNames = $meta[0];
            if ($templateNames === []) {
                return;
            }

            $fbMap = null;

            if ($preSubArgCount === -1) {
                foreach ($templateNames as $idx => $tName) {
                    if (isset($returnNode->genericTypes[$idx]) && ! isset($preExistingBindings[$tName])) {
                        if ($fbMap === null) {
                            self::$fallbackBoundTemplates ??= new WeakMap();
                            $fbMap = self::$fallbackBoundTemplates[$instance] ?? [];
                        }
                        $fbMap[$tName] = true;
                    }
                }
            } elseif ($preSubArgCount === 1 && $meta[1] && \count($templateNames) === 2) {
                $k0 = $templateNames[0];
                if (! isset($preExistingBindings[$k0])) {
                    self::$fallbackBoundTemplates ??= new WeakMap();
                    $fbMap = self::$fallbackBoundTemplates[$instance] ?? [];
                    $fbMap[$k0] = true;
                }
                if (isset($fallbackArgIndices[0]) && ! isset($preExistingBindings[$templateNames[1]])) {
                    if ($fbMap === null) {
                        self::$fallbackBoundTemplates ??= new WeakMap();
                        $fbMap = self::$fallbackBoundTemplates[$instance] ?? [];
                    }
                    $fbMap[$templateNames[1]] = true;
                }
            } else {
                foreach ($fallbackArgIndices as $idx => $_) {
                    if (isset($templateNames[$idx])) {
                        $tName = $templateNames[$idx];
                        if (! isset($preExistingBindings[$tName])) {
                            if ($fbMap === null) {
                                self::$fallbackBoundTemplates ??= new WeakMap();
                                $fbMap = self::$fallbackBoundTemplates[$instance] ?? [];
                            }
                            $fbMap[$tName] = true;
                        }
                    }
                }
            }

            if ($fbMap !== null) {
                $rawMappings = self::$classInheritedRawMappingsCache[$instance::class] ?? [];
                if ($rawMappings !== []) {
                    $declaredList = self::getDeclaredClassTemplateNames($instance::class);
                    if ($declaredList !== []) {
                        $declaredSet = array_fill_keys($declaredList, true);
                        foreach (array_keys($fbMap) as $fbTName) {
                            if (isset($rawMappings[$fbTName]) && $rawMappings[$fbTName] instanceof IdentifierTypeNode) {
                                $childName = $rawMappings[$fbTName]->name;
                                if (isset($declaredSet[$childName]) && ! isset($preExistingBindings[$childName])) {
                                    $fbMap[$childName] = true;
                                }
                            }
                        }
                    }
                }

                self::$fallbackBoundTemplates ??= new WeakMap();
                self::$fallbackBoundTemplates[$instance] = $fbMap;
                self::$fallbackBoundClasses[$instance::class] = true;
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }
    }

    /**
     * Pushes a pre-bound single-template call frame onto the stack in O(1).
     */
    public static function pushSingleTemplateFrame(string $function, string $templateName, TypeNode $type, ?object $thisObj = null): void
    {
        if (isset(self::$topCallFrame[$function])) {
            self::$callStackBindings[$function][] = self::$topCallFrame[$function];
            self::$callStackThis[$function][] = self::$topCallThis[$function] ?? null;
            self::$callStackLockedTemplates[$function][] = self::$topCallLockedTemplates[$function] ?? [];
        }

        self::$topCallFrame[$function] = [$templateName => $type];
        self::$topCallThis[$function] = $thisObj;
        unset(self::$topCallLockedTemplates[$function]);
        self::$activeCallOrder[] = $function;
    }

    /**
     * Pushes a pending generic instantiation for a constructor.
     */
    public static function pushPendingInstantiation(string $typeString, string $file): void
    {
        $resolvedTypeString = $typeString;
        $targetClass = '';

        if (str_starts_with($typeString, '?') || str_contains($typeString, '|') || str_contains($typeString, '&')) {
            $extracted = self::extractSingleGenericTypeString($typeString);
            if ($extracted !== null) {
                $resolvedTypeString = $extracted[0];
                $targetClass = SpecialTypeResolver::resolveFqcnForFile($extracted[1], $file);
            }
        } else {
            $pos = strpos($typeString, '<');
            $rawClass = $pos !== false ? trim(substr($typeString, 0, $pos)) : $typeString;
            if (! SpecialTypeResolver::isBuiltInTypeKeyword($rawClass) && ClassNameValidator::isValid($rawClass)) {
                $targetClass = SpecialTypeResolver::resolveFqcnForFile($rawClass, $file);
            }
        }

        self::$pendingInstantiations[] = [
            'typeString' => $resolvedTypeString,
            'file' => $file,
            'targetClass' => $targetClass,
            'consumed' => false,
        ];
        self::$hasPendingInstantiations = true;
    }

    /**
     * Pops the last pending generic instantiation for a constructor.
     */
    public static function popPendingInstantiation(): void
    {
        array_pop(self::$pendingInstantiations);
        self::$hasPendingInstantiations = (self::$pendingInstantiations !== []);
    }

    /**
     * Applies the last pending generic instantiation for a constructor to the given instance.
     */
    public static function applyPendingInstantiation(object $instance): void
    {
        if (! self::$hasPendingInstantiations || ! Config::isInlineGenericsEnabled()) {
            return;
        }

        $lastIdx = \count(self::$pendingInstantiations) - 1;
        if ($lastIdx < 0) {
            return;
        }

        $pending = self::$pendingInstantiations[$lastIdx];
        if (! $pending['consumed'] && $pending['targetClass'] !== '' && is_a($instance, $pending['targetClass'])) {
            self::$pendingInstantiations[$lastIdx]['consumed'] = true;
            self::bindInstance($instance, $pending['typeString'], $pending['file']);
        }
    }

    public static function applyPendingInstantiationIfUnconsumed(object $instance): void
    {
        if (! self::$hasPendingInstantiations || ! Config::isInlineGenericsEnabled()) {
            return;
        }

        $lastIdx = \count(self::$pendingInstantiations) - 1;
        if ($lastIdx < 0) {
            return;
        }

        $pending = self::$pendingInstantiations[$lastIdx];
        if (! $pending['consumed'] && $pending['targetClass'] !== '' && is_a($instance, $pending['targetClass'])) {
            self::$pendingInstantiations[$lastIdx]['consumed'] = true;
            self::bindInstance($instance, $pending['typeString'], $pending['file']);
        }
    }

    /**
     * Identifies generic argument positions that reference unbound templates and will fall back
     * to their declared default or upper bound during TemplateSubstitutor::substitute().
     *
     * @param array<string, TypeNode> $boundTemplates
     * @param array<string, TemplateTagValueNode> $declaredTemplates
     *
     * @return array{0: int, 1: array<int, true>}
     */
    public static function collectUnboundGenericArgIndices(
        TypeNode $preSubNode,
        array $boundTemplates,
        array $declaredTemplates
    ): array {
        if ($declaredTemplates === []) {
            return [0, []];
        }

        if ($preSubNode instanceof IdentifierTypeNode && isset($declaredTemplates[$preSubNode->name]) && ! isset($boundTemplates[$preSubNode->name])) {
            return [-1, []];
        }

        if (! ($preSubNode instanceof GenericTypeNode)) {
            return [0, []];
        }

        $unboundTemplates = $boundTemplates === []
            ? $declaredTemplates
            : array_diff_key($declaredTemplates, $boundTemplates);

        if ($unboundTemplates === []) {
            return [\count($preSubNode->genericTypes), []];
        }

        /** @var array<int, true> $indices */
        $indices = [];
        foreach ($preSubNode->genericTypes as $idx => $gt) {
            if (DocblockParser::typeReferencesTemplate($gt, $unboundTemplates)) {
                $indices[(int) $idx] = true;
            }
        }

        return [\count($preSubNode->genericTypes), $indices];
    }

    /**
     * Returns template names explicitly declared on the class itself.
     *
     * @return list<string>
     */
    public static function getDeclaredClassTemplateNames(string $className): array
    {
        if (isset(self::$declaredClassTemplateNamesCache[$className])) {
            return self::$declaredClassTemplateNamesCache[$className];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! interface_exists($className, false) && ! interface_exists($className) && ! trait_exists($className, false) && ! trait_exists($className) && ! enum_exists($className, false) && ! enum_exists($className)) {
            return self::$declaredClassTemplateNamesCache[$className] = [];
        }

        try {
            /** @var class-string<object> $className */
            $ref = new \ReflectionClass($className);
            $doc = StubManager::getClassDoc($className) ?? $ref->getDocComment();
            if ($doc !== false) {
                $phpDocNode = DocblockExtractor::parseDocString($doc);
                $templates = DocblockExtractor::extractTemplates($phpDocNode);

                return self::$declaredClassTemplateNamesCache[$className] = array_keys($templates);
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return self::$declaredClassTemplateNamesCache[$className] = [];
    }

    /**
     * Retrieves inherited class-level template bindings for a class name.
     *
     * @return array<string, TypeNode>
     */
    public static function getClassInheritedBindings(string $className): array
    {
        if (isset(self::$classInheritedBindingsCache[$className])) {
            return self::$classInheritedBindingsCache[$className];
        }

        if (! class_exists($className, false) && ! class_exists($className) && ! interface_exists($className, false) && ! trait_exists($className)) {
            return self::$classInheritedBindingsCache[$className] = [];
        }

        $rawBindings = [];
        $fallbackKeys = [];
        $resolved = self::computeClassInheritedBindings($className, $rawBindings, $fallbackKeys);
        self::$classInheritedRawMappingsCache[$className] = $rawBindings;
        self::$classInheritedFallbackKeysCache[$className] = $fallbackKeys;

        return self::$classInheritedBindingsCache[$className] = $resolved;
    }

    /**
     * Normalizes generic type arguments when a single type argument is supplied
     * for a 2-template collection/map whose first template is a key type (TKey of array-key).
     *
     * @param array<TypeNode> $genericTypes
     * @param array<TemplateTagValueNode> $templateList
     *
     * @return array<TypeNode>
     */
    public static function normalizeGenericArguments(array $genericTypes, array $templateList): array
    {
        $genericTypes = array_values($genericTypes);
        $templateList = array_values($templateList);

        if (\count($genericTypes) === 1 && \count($templateList) === 2) {
            $firstTemplate = $templateList[0];
            $firstBound = $firstTemplate->bound !== null ? strtolower((string) $firstTemplate->bound) : '';
            $firstName = strtolower($firstTemplate->name);

            $isKeyTemplate = $firstBound === 'array-key' || isset(self::KEY_TEMPLATE_NAMES[$firstName]);

            if ($isKeyTemplate) {
                $defaultKeyNode = $firstTemplate->default ?? $firstTemplate->bound ?? new IdentifierTypeNode('array-key');

                return [$defaultKeyNode, $genericTypes[0]];
            }
        }

        return $genericTypes;
    }

    /**
     * Marks an instance or active call frame as having template bindings inferred from a Generator's static docblock.
     */
    public static function markGeneratorInferred(?object $instance, string $function = ''): void
    {
        if ($instance !== null) {
            self::$generatorInferredInstances ??= new WeakMap();
            self::$generatorInferredInstances[$instance] = true;
        }

        if ($function !== '' && isset(self::$topCallFrame[$function])) {
            self::$generatorInferredCallFrames[$function] = true;
        }
    }

    /**
     * Checks whether an instance's template bindings were inferred from a Generator's static docblock.
     */
    public static function isGeneratorInferred(object $instance): bool
    {
        return self::$generatorInferredInstances !== null && isset(self::$generatorInferredInstances[$instance]);
    }

    /**
     * Copies bound generic template types from a source object to a cloned target object.
     * If cloned inside an active method that widens class templates via method templates in its @return type,
     * the cloned target receives the widened template bindings while the source retains its original bindings.
     */
    public static function copyInstanceBindings(object $source, object $target): void
    {
        if (self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$source])) {
            $sourceBindings = self::$instanceTemplateBindings[$source];
            $bindings = self::widenClonedBindingsFromActiveCall($target, $sourceBindings);
            self::$instanceTemplateBindings[$target] = $bindings;
            self::invalidateInstanceCaches($target);

            if (self::$fallbackBoundTemplates !== null && isset(self::$fallbackBoundTemplates[$source])) {
                $copiedFallbacks = [];
                foreach (self::$fallbackBoundTemplates[$source] as $tName => $_) {
                    if (isset($bindings[$tName]) && $bindings[$tName] === ($sourceBindings[$tName] ?? null)) {
                        $copiedFallbacks[$tName] = true;
                    }
                }
                if ($copiedFallbacks !== []) {
                    self::$fallbackBoundTemplates[$target] = $copiedFallbacks;
                }
            }

            if (self::$explicitBoundTemplates !== null && isset(self::$explicitBoundTemplates[$source])) {
                $copiedExplicit = [];
                foreach (self::$explicitBoundTemplates[$source] as $tName => $_) {
                    if (isset($bindings[$tName]) && $bindings[$tName] === ($sourceBindings[$tName] ?? null)) {
                        $copiedExplicit[$tName] = true;
                    }
                }
                if ($copiedExplicit !== []) {
                    self::$explicitBoundTemplates[$target] = $copiedExplicit;
                }
            }
        }

        if (self::isGeneratorInferred($source)) {
            self::markGeneratorInferred($target);
        }
    }

    /**
     * Pushes a new empty call frame onto the stack for a function execution.
     */
    public static function pushCallFrame(string $function, ?object $thisObj = null): void
    {
        if (isset(self::$topCallFrame[$function])) {
            self::$callStackBindings[$function][] = self::$topCallFrame[$function];
            self::$callStackThis[$function][] = self::$topCallThis[$function] ?? null;
            self::$callStackLockedTemplates[$function][] = self::$topCallLockedTemplates[$function] ?? [];
        }

        self::$topCallFrame[$function] = [];
        self::$topCallThis[$function] = $thisObj;
        unset(self::$topCallLockedTemplates[$function]);
        self::$activeCallOrder[] = $function;
    }

    /**
     * Pops the top call frame from the stack upon function completion or exception.
     */
    public static function popCallFrame(string $function): void
    {
        if (isset(self::$callStackBindings[$function])) {
            $prev = array_pop(self::$callStackBindings[$function]);
            $prevThis = array_pop(self::$callStackThis[$function]);
            $prevLocked = array_pop(self::$callStackLockedTemplates[$function]) ?? [];
            if (self::$callStackBindings[$function] === []) {
                unset(self::$callStackBindings[$function], self::$callStackThis[$function], self::$callStackLockedTemplates[$function]);
            }
            self::$topCallFrame[$function] = $prev ?? [];
            self::$topCallThis[$function] = $prevThis;
            if ($prevLocked !== []) {
                self::$topCallLockedTemplates[$function] = $prevLocked;
            } else {
                unset(self::$topCallLockedTemplates[$function]);
            }
        } else {
            unset(self::$topCallFrame[$function], self::$topCallThis[$function], self::$topCallLockedTemplates[$function], self::$generatorInferredCallFrames[$function]);
        }

        $count = \count(self::$activeCallOrder);
        if ($count > 0 && self::$activeCallOrder[$count - 1] === $function) {
            array_pop(self::$activeCallOrder);
        } elseif ($count > 1) {
            self::popActiveCallOrder($function);
        }
    }

    /**
     * Clears and initializes a fresh call frame for a function call.
     *
     * @param array<string, TemplateTagValueNode> $templates
     */
    public static function clearCallBindings(string $function, array $templates, ?object $thisObj = null): void
    {
        self::pushCallFrame($function, $thisObj);
    }

    private static function popActiveCallOrder(string $function): void
    {
        $count = \count(self::$activeCallOrder);
        if ($count > 0 && self::$activeCallOrder[$count - 1] === $function) {
            array_pop(self::$activeCallOrder);

            return;
        }

        for ($i = $count - 2; $i >= 0; $i--) {
            if (self::$activeCallOrder[$i] === $function) {
                array_splice(self::$activeCallOrder, $i, 1);

                break;
            }
        }
    }

    /**
     * Checks whether a template declaration has an F-bound (self-referential upper bound like T of Comparable<T>).
     */
    public static function isFBounded(TemplateTagValueNode $templateNode, string $context = ''): bool
    {
        if ($templateNode->bound === null) {
            return false;
        }

        $templateName = $templateNode->name;
        $contextKey = $context !== '' ? $context : spl_object_hash($templateNode);

        if (isset(self::$isFBoundCache[$contextKey][$templateName])) {
            return self::$isFBoundCache[$contextKey][$templateName];
        }

        return self::$isFBoundCache[$contextKey][$templateName] = DocblockParser::typeReferencesTemplate(
            $templateNode->bound,
            [$templateName => true]
        );
    }

    /**
     * Retrieves static class-level bindings including declared template defaults.
     *
     * @param class-string<object> $className
     *
     * @return array<string, TypeNode>
     */
    public static function getClassStaticBindings(string $className): array
    {
        if (isset(self::$classStaticBindingsCache[$className])) {
            return self::$classStaticBindingsCache[$className];
        }

        $bindings = self::getClassInheritedBindings($className);

        foreach (self::classTemplateDefaults($className) as $tName => $default) {
            if (! isset($bindings[$tName])) {
                $bindings[$tName] = $default;
            }
        }

        return self::$classStaticBindingsCache[$className] = $bindings;
    }

    /**
     * Retrieves currently bound template types for a function call or object instance / static class.
     *
     * @param array<string, TemplateTagValueNode> $templates
     *
     * @return array<string, TypeNode>
     */
    public static function getBoundTemplates(string $function, object|string|null $thisOrClass, array $templates): array
    {
        $bindings = [];
        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

        if ($thisObj !== null) {
            $className = $thisObj::class;
            [$classHierarchyTemplates] = self::hierarchyTemplatesForClass($className);

            if ($classHierarchyTemplates !== []) {
                $isCtor = \strlen($function) > 13 && substr_compare($function, '::__construct', -13, 13, true) === 0;
                if ($isCtor) {
                    self::ensureInstanceInherited($thisObj);
                    $bindings = self::$instanceTemplateBindings[$thisObj] ?? [];
                } else {
                    $bindings = self::getInstanceBindingsFast($thisObj);
                }

                $methodTemplates = self::getMethodTemplates($function);
                if ($methodTemplates !== []) {
                    foreach ($methodTemplates as $methodTName => $_) {
                        unset($bindings[$methodTName]);
                    }
                }
            }
        } else {
            $className = \is_string($thisOrClass) && $thisOrClass !== ''
                ? $thisOrClass
                : (str_contains($function, '::') ? explode('::', $function, 2)[0] : '');

            if ($className !== '' && (class_exists($className, false) || class_exists($className) || interface_exists($className) || trait_exists($className))) {
                $classBindings = self::getClassStaticBindings($className);
                $bindings = $classBindings;

                $methodTemplates = self::getMethodTemplates($function);
                if ($methodTemplates !== []) {
                    foreach ($methodTemplates as $methodTName => $_) {
                        unset($bindings[$methodTName]);
                    }
                }
            }
        }

        $topFrame = self::$topCallFrame[$function] ?? null;
        if ($topFrame !== null) {
            $bindings = $bindings === []
                ? $topFrame
                : [...$bindings, ...$topFrame];
        }

        return $bindings;
    }

    public static function hasInstanceBindings(object $instance): bool
    {
        if (self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$instance])) {
            return true;
        }

        self::ensureInstanceInherited($instance);

        return self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$instance]);
    }

    /**
     * Retrieves all bound template TypeNodes for a specific object instance.
     *
     * @return array<string, TypeNode>
     */
    public static function getBoundTemplatesForInstance(object $instance): array
    {
        if (self::$instanceTemplateBindings === null || ! isset(self::$instanceTemplateBindings[$instance])) {
            self::ensureInstanceInherited($instance);
        }

        $bindings = (self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$instance]))
            ? self::$instanceTemplateBindings[$instance]
            : [];

        $className = $instance::class;
        $defaults = self::$classTemplateDefaultsCache[$className] ?? self::classTemplateDefaults($className);
        if ($defaults !== []) {
            foreach ($defaults as $tName => $default) {
                if (! isset($bindings[$tName])) {
                    $bindings[$tName] = $default;
                }
            }
        }

        return $bindings;
    }

    /**
     * Fast O(1) lookup for a single bound template on an instance without merging defaults or copying arrays.
     */
    public static function getInstanceBoundTypeFast(object $instance, string $templateName): ?TypeNode
    {
        if (self::$instanceTemplateBindings === null) {
            return null;
        }

        return self::$instanceTemplateBindings[$instance][$templateName] ?? null;
    }

    /**
     * Fast O(1) retrieval of an instance's bound templates, resolving inherited bindings and defaults only when needed.
     *
     * @return array<string, TypeNode>
     */
    public static function getInstanceBindingsFast(object $instance): array
    {
        $bindings = self::$instanceTemplateBindings !== null
            ? (self::$instanceTemplateBindings[$instance] ?? null)
            : null;

        $className = $instance::class;

        if ($bindings === null) {
            if (self::$pendingCloneSource !== null && is_a($instance, self::$pendingCloneSource::class)) {
                self::copyInstanceBindings(self::$pendingCloneSource, $instance);
                $bindings = self::$instanceTemplateBindings[$instance] ?? [];
            } elseif (! isset(self::$noInheritedBindingsClasses[$className])) {
                self::resolveInheritedTemplates($instance, $className);
                $bindings = self::$instanceTemplateBindings[$instance] ?? [];
            } else {
                $bindings = [];
            }
        }

        $defaults = self::$classTemplateDefaultsCache[$className] ?? self::classTemplateDefaults($className);
        if ($defaults !== []) {
            foreach ($defaults as $tName => $default) {
                if (! isset($bindings[$tName])) {
                    $bindings[$tName] = $default;
                }
            }
        }

        return $bindings;
    }

    /**
     * Retrieves all declared template variances ('covariant', 'contravariant', or 'invariant') for an object instance.
     *
     * @return array<string, string>
     */
    public static function getTemplateVariances(object $instance): array
    {
        $className = $instance::class;

        if (isset(self::$templateVariancesCache[$className])) {
            return self::$templateVariancesCache[$className];
        }

        try {
            $stubDoc = StubManager::getClassDoc($className);
            $ref = new \ReflectionClass($instance);
            $classDoc = $stubDoc ?? $ref->getDocComment();

            if ($classDoc !== false) {
                $classPhpDocNode = DocblockExtractor::parseDocString($classDoc);

                return self::$templateVariancesCache[$className] = DocblockExtractor::extractTemplateVariances($classPhpDocNode);
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection errors
        }

        return self::$templateVariancesCache[$className] = [];
    }

    /**
     * Checks if a template name is declared as a method-level template on the given function/method.
     */
    public static function isMethodTemplate(string $function, string $templateName): bool
    {
        if ($function === '' || (! str_contains($function, '::') && ! DocblockParser::isClosureKey($function))) {
            return false;
        }

        if (isset(self::$isMethodTemplateCache[$function][$templateName])) {
            return self::$isMethodTemplateCache[$function][$templateName];
        }

        $methodTemplates = self::getMethodTemplates($function);

        return self::$isMethodTemplateCache[$function][$templateName] = isset($methodTemplates[$templateName]);
    }

    /**
     * Returns declared method-level templates for the given function or method.
     *
     * @return array<string, TemplateTagValueNode>
     */
    public static function getMethodTemplates(string $function): array
    {
        if ($function === '' || (! str_contains($function, '::') && ! DocblockParser::isClosureKey($function))) {
            return [];
        }

        if (isset(self::$methodTemplatesCache[$function])) {
            return self::$methodTemplatesCache[$function];
        }

        return self::$methodTemplatesCache[$function] = DocblockParser::parse($function)['templates'];
    }

    /**
     * Checks if a template name is bound in the current instance, static class, or call stack frame.
     */
    public static function isBound(string $function, object|string|null $thisOrClass, string $templateName): bool
    {
        if (isset(self::$topCallFrame[$function][$templateName])) {
            return true;
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

        if ($thisObj !== null) {
            if (self::isMethodTemplate($function, $templateName)) {
                return false;
            }

            if (self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$thisObj][$templateName])) {
                return true;
            }

            if (self::$instanceTemplateBindings === null || ! isset(self::$instanceTemplateBindings[$thisObj])) {
                self::ensureInstanceInherited($thisObj);
            }

            $isCtor = \strlen($function) > 13 && substr_compare($function, '::__construct', -13, 13, true) === 0;
            $instanceBindings = $isCtor
                ? (self::$instanceTemplateBindings[$thisObj] ?? [])
                : self::getBoundTemplatesForInstance($thisObj);

            return isset($instanceBindings[$templateName]);
        }

        $className = \is_string($thisOrClass) && $thisOrClass !== ''
            ? $thisOrClass
            : (str_contains($function, '::') ? explode('::', $function, 2)[0] : '');

        if ($className !== '' && (class_exists($className, false) || class_exists($className) || interface_exists($className) || trait_exists($className))) {
            if (self::isMethodTemplate($function, $templateName)) {
                return false;
            }

            $classBindings = self::getClassStaticBindings($className);

            return isset($classBindings[$templateName]);
        }

        return false;
    }

    /**
     * Retrieves the bound TypeNode for a template name from instance, static class, or call stack context.
     */
    public static function getBoundType(string $function, object|string|null $thisOrClass, string $templateName): ?TypeNode
    {
        if (isset(self::$topCallFrame[$function][$templateName])) {
            return self::$topCallFrame[$function][$templateName];
        }

        $thisObj = \is_object($thisOrClass) ? $thisOrClass : null;

        if ($thisObj !== null) {
            if (self::isMethodTemplate($function, $templateName)) {
                return null;
            }

            if (self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$thisObj][$templateName])) {
                return self::$instanceTemplateBindings[$thisObj][$templateName];
            }

            if (self::$instanceTemplateBindings === null || ! isset(self::$instanceTemplateBindings[$thisObj])) {
                self::ensureInstanceInherited($thisObj);
            }

            $isCtor = \strlen($function) > 13 && substr_compare($function, '::__construct', -13, 13, true) === 0;
            $instanceBindings = $isCtor
                ? (self::$instanceTemplateBindings[$thisObj] ?? [])
                : self::getBoundTemplatesForInstance($thisObj);

            return $instanceBindings[$templateName] ?? null;
        }

        $className = \is_string($thisOrClass) && $thisOrClass !== ''
            ? $thisOrClass
            : (str_contains($function, '::') ? explode('::', $function, 2)[0] : '');

        if ($className !== '' && (class_exists($className, false) || class_exists($className) || interface_exists($className) || trait_exists($className))) {
            if (self::isMethodTemplate($function, $templateName)) {
                return null;
            }

            $classBindings = self::getClassStaticBindings($className);

            return $classBindings[$templateName] ?? null;
        }

        return null;
    }

    /**
     * Binds an inferred TypeNode to a template parameter for an instance or call stack frame.
     */
    public static function bindTemplate(string $function, ?object $thisObj, string $templateName, TypeNode $inferredType): void
    {
        if (
            $inferredType instanceof GenericTypeNode
            && \in_array(strtolower((string) $inferredType->type), ['key-of', 'value-of'], true)
        ) {
            $inferredType = self::expandKeyOrValueOf($inferredType) ?? $inferredType;
        }

        if ($thisObj !== null && ! self::isMethodTemplate($function, $templateName)) {
            self::$instanceTemplateBindings ??= new WeakMap();
            $prev = self::$instanceTemplateBindings[$thisObj] ?? null;
            $bindings = $prev ?? [];
            $bindings[$templateName] = $inferredType;

            $className = $thisObj::class;
            if (! isset(self::$noInheritedBindingsClasses[$className])) {
                if (! isset(self::$classInheritedRawMappingsCache[$className])) {
                    self::getClassInheritedBindings($className);
                }
                self::syncMappedTemplateBindings($thisObj, $bindings, $templateName, $inferredType, false, true);
            }

            self::$instanceTemplateBindings ??= new WeakMap();
            self::$instanceTemplateBindings[$thisObj] = $bindings;
            if ($prev !== null) {
                self::invalidateInstanceCaches($thisObj);
            }
            if (isset(self::$fallbackBoundClasses[$className])) {
                self::clearFallbackBound($thisObj, $templateName);
            }
        } else {
            if (! isset(self::$topCallFrame[$function])) {
                self::$topCallFrame[$function] = [$templateName => $inferredType];
                self::$topCallThis[$function] = null;
                self::$activeCallOrder[] = $function;
            } else {
                self::$topCallFrame[$function][$templateName] = $inferredType;
            }
        }
    }

    /**
     * Returns a compact tuple for non-propagating, 1- or 2-template concrete-identifier GenericTypeNodes
     * eligible for zero-call inline validation:
     * - 1 template: array{0: string, 1: string, 2: string} [className, t0Name, t0Ident]
     * - 2 templates: array{0: string, 1: string, 2: string, 3: string, 4: string} [className, t0Name, t0Ident, t1Name, t1Ident]
     *
     * @return array{0: string, 1: string, 2: string}|array{0: string, 1: string, 2: string, 3: string, 4: string}|null
     */
    public static function getFastGenericSpec(GenericTypeNode $typeNode): ?array
    {
        self::$compiledNodeBindPlanCache ??= new WeakMap();
        $plan = self::$compiledNodeBindPlanCache[$typeNode] ?? null;

        if ($plan === null) {
            $rawClass = (string) $typeNode->type;
            if (isset(self::CONTEXT_SELF_REFERENCES[strtolower($rawClass)])) {
                $plan = ['isRelative' => true];
            } else {
                $plan = self::compileGenericBindingPlan($typeNode, $rawClass);
            }
            self::$compiledNodeBindPlanCache[$typeNode] = $plan;
        }

        if ($plan['isRelative'] || $plan['skip'] || $plan['hasPropagation'] || ! $plan['allStaticValid']) {
            return null;
        }

        if ($plan['fastKind'] === 1) {
            return [$plan['className'], $plan['k0'], $plan['e0']];
        }

        if ($plan['fastKind'] === 2) {
            return [$plan['className'], $plan['k0'], $plan['e0'], $plan['k1'], $plan['e1']];
        }

        return null;
    }

    /**
     * Binds generic template types to an object instance or validates variance against an existing binding.
     * With $refineOnly, an existing binding is never replaced by a less specific one (downward propagation).
     */
    public static function bindInstanceFromNode(
        object $instance,
        GenericTypeNode $typeNode,
        string $context = '',
        bool $forceBind = false,
        bool $refineOnly = false,
        bool $allowBoundSpecialization = false
    ): ?ErrorMessage {
        if (! $forceBind && self::$instanceTemplateBindings !== null && self::$compiledNodeBindPlanCache !== null) {
            $fastBindings = self::$instanceTemplateBindings[$instance] ?? null;
            if ($fastBindings !== null) {
                $fastPlan = self::$compiledNodeBindPlanCache[$typeNode] ?? null;
                if ($fastPlan !== null && ! $fastPlan['isRelative'] && $fastPlan['fastKind'] > 0 && ($instance instanceof $fastPlan['className'])) {
                    $fastHit = $fastPlan['fastKind'] === 1
                        ? (($b0 = $fastBindings[$fastPlan['k0']] ?? null) instanceof IdentifierTypeNode && $b0->name === $fastPlan['e0'])
                        : (($b0 = $fastBindings[$fastPlan['k0']] ?? null) instanceof IdentifierTypeNode && $b0->name === $fastPlan['e0']
                            && ($b1 = $fastBindings[$fastPlan['k1']] ?? null) instanceof IdentifierTypeNode && $b1->name === $fastPlan['e1']);

                    if (
                        $fastHit
                        && ($context === '' || self::$generatorInferredCallFrames === [])
                        && (self::$fallbackBoundTemplates === null || ! isset(self::$fallbackBoundTemplates[$instance]))
                    ) {
                        self::ensurePropagatedFast($instance, $fastBindings);

                        return null;
                    }
                }
            }
        }

        self::$compiledNodeBindPlanCache ??= new WeakMap();
        $plan = self::$compiledNodeBindPlanCache[$typeNode] ?? null;

        if ($plan === null) {
            $rawClass = (string) $typeNode->type;
            if (isset(self::CONTEXT_SELF_REFERENCES[strtolower($rawClass)])) {
                $plan = ['isRelative' => true];
            } else {
                $plan = self::compileGenericBindingPlan($typeNode, $rawClass);
            }
            self::$compiledNodeBindPlanCache[$typeNode] = $plan;
        }

        if ($plan['isRelative']) {
            $actualClass = $instance::class;
            self::$compiledRelativeNodeBindPlanCache ??= new WeakMap();
            $relativePlans = self::$compiledRelativeNodeBindPlanCache[$typeNode] ?? [];

            if (! isset($relativePlans[$actualClass])) {
                $relativePlans[$actualClass] = self::compileGenericBindingPlan($typeNode, $actualClass);
                self::$compiledRelativeNodeBindPlanCache[$typeNode] = $relativePlans;
            }

            $plan = $relativePlans[$actualClass];
        }

        if ($plan['skip']) {
            return null;
        }

        /** @var class-string<object> $className */
        $className = $plan['className'];

        if (! ($instance instanceof $className)) {
            return null;
        }

        $actualClass = $instance::class;
        if (! isset(self::$noInheritedBindingsClasses[$actualClass])) {
            self::resolveInheritedTemplates($instance, $className);
        }

        if (! $forceBind && ! $allowBoundSpecialization && ! $refineOnly) {
            $defaults = self::$classTemplateDefaultsCache[$actualClass] ?? self::classTemplateDefaults($actualClass);
            if ($defaults !== []) {
                self::$instanceTemplateBindings ??= new WeakMap();
                $currentInstBindings = self::$instanceTemplateBindings[$instance] ?? [];
                $defaultsApplied = false;

                foreach ($defaults as $defName => $defType) {
                    if (! isset($currentInstBindings[$defName])) {
                        $currentInstBindings[$defName] = $defType;
                        $defaultsApplied = true;
                    }
                }

                if ($defaultsApplied) {
                    self::$instanceTemplateBindings[$instance] = $currentInstBindings;
                    self::invalidateInstanceCaches($instance);
                }
            }
        }

        $existingBindings = self::$instanceTemplateBindings !== null
            ? (self::$instanceTemplateBindings[$instance] ?? null)
            : null;

        if (
            $existingBindings === null
            && $plan['staticBindings'] !== null
            && ! $refineOnly
            && isset(self::$noInheritedBindingsClasses[$actualClass])
            && self::$generatorInferredCallFrames === []
        ) {
            self::$instanceTemplateBindings ??= new WeakMap();
            self::$instanceTemplateBindings[$instance] = $plan['staticBindings'];
            foreach ($plan['staticBindings'] as $sbName => $_) {
                self::markExplicitBound($instance, $sbName);
            }
            self::invalidateInstanceCaches($instance);
            self::ensurePropagatedFast($instance, $plan['staticBindings']);

            return null;
        }

        if (
            $existingBindings !== null
            && $plan['allStaticValid']
            && ! $forceBind
            && (self::$fallbackBoundTemplates === null || ! isset(self::$fallbackBoundTemplates[$instance]))
        ) {
            $allFastMatched = true;

            foreach ($plan['items'] as $item) {
                $tName = $item['name'];
                if (! isset($existingBindings[$tName])) {
                    $allFastMatched = false;

                    break;
                }

                if ($item['isWildcardOrMixed']) {
                    continue;
                }

                $existingTypeNode = $existingBindings[$tName];
                $expectedTypeNode = $item['expected'];

                if ($existingTypeNode === $expectedTypeNode) {
                    continue;
                }

                if (
                    $item['identName'] !== null
                    && $existingTypeNode instanceof IdentifierTypeNode
                    && $existingTypeNode->name === $item['identName']
                ) {
                    continue;
                }

                if (
                    ! self::$forceInvariantBinding
                    && $item['unionNames'] !== null
                    && $existingTypeNode instanceof IdentifierTypeNode
                    && isset($item['unionNames'][$existingTypeNode->name])
                ) {
                    continue;
                }

                if (
                    $existingTypeNode::class === $expectedTypeNode::class
                    && (string) $existingTypeNode === (string) $expectedTypeNode
                ) {
                    continue;
                }

                $allFastMatched = false;

                break;
            }

            if ($allFastMatched) {
                if (self::$generatorInferredCallFrames !== [] && self::$activeCallOrder !== []) {
                    $activeFunc = end(self::$activeCallOrder);
                    if ($activeFunc !== false && isset(self::$generatorInferredCallFrames[$activeFunc])) {
                        self::$generatorInferredInstances ??= new WeakMap();
                        if (! isset(self::$generatorInferredInstances[$instance])) {
                            self::$generatorInferredInstances[$instance] = true;
                        }
                    }
                }

                self::ensurePropagatedFast($instance, $existingBindings);

                return null;
            }
        }

        try {
            $templates = $plan['templates'];
            $classVariances = $plan['classVariances'];
            $templateList = $plan['templateList'];
            $normalizedTypeArgs = $plan['normalizedTypeArgs'];

            self::$instanceTemplateBindings ??= new WeakMap();
            $candidateBindings = self::$instanceTemplateBindings[$instance] ?? [];

            $itemsByIndex = [];
            foreach ($plan['items'] as $item) {
                $itemsByIndex[$item['index']] = $item;
                if (! $item['isWildcardOrMixed']) {
                    $candidateBindings[$item['name']] = $item['expected'];
                }
            }

            foreach ($templateList as $index => $templateTag) {
                if (! isset($normalizedTypeArgs[$index])) {
                    continue;
                }

                $planItem = $itemsByIndex[$index] ?? null;

                $err = self::bindSingleTemplateArgument(
                    $instance,
                    $className,
                    $normalizedTypeArgs[$index],
                    $typeNode->variances[$index] ?? GenericTypeNode::VARIANCE_INVARIANT,
                    $templateTag,
                    $classVariances,
                    $context,
                    $forceBind,
                    $candidateBindings,
                    $refineOnly,
                    $planItem !== null && $planItem['symbolValid'],
                    $planItem !== null && $planItem['boundSatisfied'],
                    $allowBoundSpecialization
                );
                if ($err !== null) {
                    return $err;
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection or parsing errors
        }

        $currentBindings = self::$instanceTemplateBindings[$instance] ?? [];
        self::ensurePropagatedFast($instance, $currentBindings);

        return null;
    }

    /**
     * Pre-compiles static template metadata, argument normalization, symbol validity,
     * and non-dependent upper bounds for a (GenericTypeNode, className) pair.
     *
     * @return array{
     *     isRelative: false,
     *     skip: bool,
     *     className: string,
     *     templates: array<string, TemplateTagValueNode>,
     *     classVariances: array<string, string>,
     *     templateList: list<TemplateTagValueNode>,
     *     normalizedTypeArgs: array<TypeNode>,
     *     hasPropagation: bool,
     *     allStaticValid: bool,
     *     staticBindings: ?array<string, TypeNode>,
     *     fastKind: int,
     *     k0: string,
     *     e0: string,
     *     k1: string,
     *     e1: string,
     *     items: list<array{
     *         index: int,
     *         name: string,
     *         expected: TypeNode,
     *         identName: ?string,
     *         usageVariance: string,
     *         isWildcardOrMixed: bool,
     *         symbolValid: bool,
     *         boundSatisfied: bool,
     *         unionNames: ?array<string, true>
     *     }>
     * }
     */
    private static function compileGenericBindingPlan(GenericTypeNode $typeNode, string $className): array
    {
        $sigKey = (string) $typeNode;
        if (isset(self::$compiledBindPlanBySigCache[$className][$sigKey])) {
            return self::$compiledBindPlanBySigCache[$className][$sigKey];
        }

        if (! ClassNameValidator::isValid($className) || ! self::isRealTypeSymbol($className)) {
            return self::$compiledBindPlanBySigCache[$className][$sigKey] = [
                'isRelative' => false,
                'skip' => true,
                'className' => $className,
                'templates' => [],
                'classVariances' => [],
                'templateList' => [],
                'normalizedTypeArgs' => [],
                'hasPropagation' => false,
                'allStaticValid' => false,
                'staticBindings' => null,
                'fastKind' => 0,
                'k0' => '',
                'e0' => '',
                'k1' => '',
                'e1' => '',
                'items' => [],
            ];
        }

        try {
            [$templates, $classVariances] = self::hierarchyTemplatesForClass($className);
            $templateList = array_values($templates);
            $normalizedTypeArgs = self::normalizeGenericArguments($typeNode->genericTypes, $templateList);
            $hasPropagation = self::propagationPlan($className) !== [];
            $items = [];
            $allStaticValid = true;

            foreach ($templateList as $index => $templateTag) {
                if (! isset($normalizedTypeArgs[$index])) {
                    continue;
                }

                $expectedTypeNode = $normalizedTypeArgs[$index];
                if (
                    $expectedTypeNode instanceof GenericTypeNode
                    && \in_array(strtolower((string) $expectedTypeNode->type), ['key-of', 'value-of'], true)
                ) {
                    $expanded = self::expandKeyOrValueOf($expectedTypeNode);
                    if ($expanded !== null) {
                        $expectedTypeNode = $expanded;
                        $normalizedTypeArgs[$index] = $expanded;
                    }
                }
                $identName = $expectedTypeNode instanceof IdentifierTypeNode ? $expectedTypeNode->name : null;
                $isWildcardOrMixed = ($identName !== null && ($identName === '*' || strtolower($identName) === 'mixed'));

                $symbolValid = true;
                if ($identName !== null) {
                    if (str_contains($identName, '::')) {
                        $targetClass = explode('::', $identName, 2)[0];
                        $symbolValid = self::isRealTypeSymbol($targetClass);
                    } else {
                        $symbolValid = SpecialTypeResolver::isBuiltInTypeKeyword($identName)
                            || self::isRealTypeSymbol($identName);
                    }
                } elseif ($expectedTypeNode instanceof ConstTypeNode && $expectedTypeNode->constExpr instanceof ConstFetchNode && $expectedTypeNode->constExpr->className !== '') {
                    $symbolValid = self::isRealTypeSymbol($expectedTypeNode->constExpr->className);
                }

                $boundSatisfied = true;
                if ($symbolValid && $templateTag->bound !== null && ! $isWildcardOrMixed) {
                    if (self::isFBounded($templateTag, $className) || DocblockParser::typeReferencesTemplate($templateTag->bound, $templates)) {
                        $boundSatisfied = false;
                    } else {
                        $boundSatisfied = self::checkVariance($expectedTypeNode, $templateTag->bound, GenericTypeNode::VARIANCE_COVARIANT);
                    }
                }

                if (! $symbolValid || ! $boundSatisfied) {
                    $allStaticValid = false;
                }

                $declaredVar = $classVariances[$templateTag->name] ?? GenericTypeNode::VARIANCE_INVARIANT;
                $usageVar = $typeNode->variances[$index] ?? GenericTypeNode::VARIANCE_INVARIANT;
                $unionNames = null;
                if (
                    $expectedTypeNode instanceof UnionTypeNode
                    && $declaredVar !== GenericTypeNode::VARIANCE_CONTRAVARIANT
                    && $usageVar !== GenericTypeNode::VARIANCE_CONTRAVARIANT
                ) {
                    $uNames = [];
                    foreach ($expectedTypeNode->types as $uMember) {
                        if ($uMember instanceof IdentifierTypeNode) {
                            $uNames[$uMember->name] = true;
                        }
                    }
                    if ($uNames !== []) {
                        $unionNames = $uNames;
                    }
                }

                $items[] = [
                    'index' => $index,
                    'name' => $templateTag->name,
                    'expected' => $expectedTypeNode,
                    'identName' => $identName,
                    'usageVariance' => $usageVar,
                    'isWildcardOrMixed' => $isWildcardOrMixed,
                    'symbolValid' => $symbolValid,
                    'boundSatisfied' => $boundSatisfied,
                    'unionNames' => $unionNames,
                ];
            }

            $staticBindings = null;
            if ($allStaticValid && $items !== []) {
                $allConcrete = true;
                $sb = [];
                foreach ($items as $item) {
                    if ($item['isWildcardOrMixed'] || $item['usageVariance'] === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
                        $allConcrete = false;

                        break;
                    }
                    $sb[$item['name']] = $item['expected'];
                }
                if ($allConcrete) {
                    $staticBindings = $sb;
                }
            }

            $fastKind = 0;
            $k0 = '';
            $e0 = '';
            $k1 = '';
            $e1 = '';
            $itemCount = \count($items);
            if ($allStaticValid && $itemCount === 1 && ! $items[0]['isWildcardOrMixed'] && $items[0]['identName'] !== null) {
                $fastKind = 1;
                $k0 = $items[0]['name'];
                $e0 = $items[0]['identName'];
            } elseif (
                $allStaticValid
                && $itemCount === 2
                && ! $items[0]['isWildcardOrMixed'] && $items[0]['identName'] !== null
                && ! $items[1]['isWildcardOrMixed'] && $items[1]['identName'] !== null
            ) {
                $fastKind = 2;
                $k0 = $items[0]['name'];
                $e0 = $items[0]['identName'];
                $k1 = $items[1]['name'];
                $e1 = $items[1]['identName'];
            }

            return self::$compiledBindPlanBySigCache[$className][$sigKey] = [
                'isRelative' => false,
                'skip' => false,
                'className' => $className,
                'templates' => $templates,
                'classVariances' => $classVariances,
                'templateList' => $templateList,
                'normalizedTypeArgs' => $normalizedTypeArgs,
                'hasPropagation' => $hasPropagation,
                'allStaticValid' => $allStaticValid,
                'staticBindings' => $staticBindings,
                'fastKind' => $fastKind,
                'k0' => $k0,
                'e0' => $e0,
                'k1' => $k1,
                'e1' => $e1,
                'items' => $items,
            ];
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return [
                'isRelative' => false,
                'skip' => false,
                'className' => $className,
                'templates' => [],
                'classVariances' => [],
                'templateList' => [],
                'normalizedTypeArgs' => [],
                'hasPropagation' => false,
                'allStaticValid' => false,
                'staticBindings' => null,
                'fastKind' => 0,
                'k0' => '',
                'e0' => '',
                'k1' => '',
                'e1' => '',
                'items' => [],
            ];
        }
    }

    /**
     * Checks whether a template's default type is an unspecialized placeholder (e.g. mixed or repeating its own bound).
     */
    public static function isUnspecializedDefault(TemplateTagValueNode $templateTag): bool
    {
        if ($templateTag->default === null) {
            return true;
        }

        if ($templateTag->default instanceof IdentifierTypeNode) {
            if (strtolower($templateTag->default->name) === 'mixed') {
                return true;
            }
        }

        if ($templateTag->bound !== null && (string) $templateTag->default === (string) $templateTag->bound) {
            return true;
        }

        return false;
    }

    /**
     * Validates declared template defaults (`@template T of Bound = Default`) against their
     * upper bounds, including cross-template defaults/bounds. Skips unspecialized placeholders
     * (`mixed` or repeating the bound) and non-concrete/unloaded symbols.
     *
     * @param array<string, TemplateTagValueNode> $allTemplates
     */
    public static function validateTemplateDefaults(array $allTemplates, string $context = ''): ?ErrorMessage
    {
        if ($allTemplates === []) {
            return null;
        }

        if ($context !== '' && isset(self::$validatedTemplateDefaultsCache[$context])) {
            return null;
        }

        $hasSpecializedDefault = false;
        /** @var array<string, TypeNode> $concreteDefaults */
        $concreteDefaults = [];

        foreach ($allTemplates as $tName => $templateTag) {
            if ($templateTag->default !== null && ! self::isUnspecializedDefault($templateTag)) {
                $hasSpecializedDefault = true;
                $concreteDefaults[$tName] = $templateTag->default;
            }
        }

        if (! $hasSpecializedDefault) {
            if ($context !== '') {
                self::$validatedTemplateDefaultsCache[$context] = true;
            }

            return null;
        }

        foreach ($allTemplates as $tName => $templateTag) {
            if ($templateTag->bound === null || $templateTag->default === null || self::isUnspecializedDefault($templateTag)) {
                continue;
            }

            $defaultNode = $templateTag->default;
            $boundNode = $templateTag->bound;

            if ($concreteDefaults !== []) {
                $otherDefaults = $concreteDefaults;
                unset($otherDefaults[$tName]);

                if ($otherDefaults !== []) {
                    if (DocblockParser::typeReferencesTemplate($defaultNode, $otherDefaults)) {
                        $defaultNode = TemplateSubstitutor::substitute($defaultNode, $otherDefaults);
                    }
                    if (DocblockParser::typeReferencesTemplate($boundNode, $otherDefaults)) {
                        $boundNode = TemplateSubstitutor::substitute($boundNode, $otherDefaults);
                    }
                }
            }

            if (
                DocblockParser::typeReferencesTemplate($defaultNode, $allTemplates)
                || DocblockParser::typeReferencesTemplate($boundNode, $allTemplates)
            ) {
                continue;
            }

            if ($context !== '') {
                $defaultNode = SpecialTypeResolver::resolve($defaultNode, $context);
                $boundNode = SpecialTypeResolver::resolve($boundNode, $context);
            }

            if (
                ! DocblockParser::isConcreteTypeForBoundCheck($defaultNode)
                || ! DocblockParser::isConcreteTypeForBoundCheck($boundNode)
            ) {
                continue;
            }

            $satisfiesBound = false;
            if ($defaultNode instanceof ConstTypeNode) {
                $litOk = false;
                $litVal = self::extractLiteralConstValue($defaultNode, $litOk);
                if ($litOk) {
                    $satisfiesBound = \TypePHP\Internal\RuntimeTypeChecker::getRegistry()->validate($litVal, $boundNode, '') === null;
                }
            }

            if (! $satisfiesBound && ! self::checkVariance($defaultNode, $boundNode, GenericTypeNode::VARIANCE_COVARIANT)) {
                $prefix = $context !== '' ? "{$context}(): " : '';

                return ErrorFactory::createError(
                    "{$prefix}Generic type argument {$defaultNode} (default) does not satisfy upper bound {$boundNode} of template {$tName}"
                );
            }
        }

        if ($context !== '') {
            self::$validatedTemplateDefaultsCache[$context] = true;
        }

        return null;
    }

    /**
     * Binds declared default template types onto an instance for any template not yet bound.
     *
     * @param array<string, TemplateTagValueNode> $classTemplates
     */
    public static function applyClassTemplateDefaults(object $instance, array $classTemplates): void
    {
        if ($classTemplates === [] || self::classTemplateDefaults($instance::class) === []) {
            return;
        }

        self::ensureInstanceInherited($instance);
        self::$instanceTemplateBindings ??= new WeakMap();
        $bindings = self::$instanceTemplateBindings[$instance] ?? [];
        $changed = false;

        foreach ($classTemplates as $tName => $templateTag) {
            if (! isset($bindings[$tName]) && $templateTag->default !== null && ! self::isUnspecializedDefault($templateTag)) {
                $bindings[$tName] = $templateTag->default;
                self::markFallbackBound($instance, $tName);
                $changed = true;
            }
        }

        if ($changed) {
            self::$instanceTemplateBindings[$instance] = $bindings;
            self::invalidateInstanceCaches($instance);
        }
    }

    /**
     * Builds the per-class propagation plan: non-static properties whose declared type is generic.
     * ReflectionProperty descriptors are reusable across instances, so propagation allocates nothing per instance.
     *
     * @return list<array{prop: \ReflectionProperty, type: GenericTypeNode, hasHooks: bool, identityClass: ?string, identityTemplateNames: list<string>}>
     */
    private static function propagationPlan(string $className): array
    {
        if (isset(self::$propagationPlanCache[$className])) {
            return self::$propagationPlanCache[$className];
        }

        $plan = [];
        $classTemplates = DocblockParser::parseClassTemplates($className);

        if ($classTemplates !== []) {
            try {
                /** @var class-string<object> $className */
                $ref = self::$refClassCache[$className] ??= new \ReflectionClass($className);
                foreach ($ref->getProperties() as $prop) {
                    if ($prop->isStatic()) {
                        continue;
                    }
                    if (\PHP_VERSION_ID >= 80400 && $prop->isVirtual()) {
                        continue;
                    }

                    $propType = DocblockParser::parseProperty($className, $prop->getName());
                    if ($propType instanceof GenericTypeNode && DocblockParser::typeReferencesTemplate($propType, $classTemplates)) {
                        $identityClass = null;
                        /** @var list<string> $identityTemplateNames */
                        $identityTemplateNames = [];
                        $declaredClass = ltrim($propType->type instanceof IdentifierTypeNode ? $propType->type->name : (string) $propType->type, '\\');
                        if (class_exists($declaredClass, false) || interface_exists($declaredClass, false)) {
                            [$propTemplates] = self::hierarchyTemplatesForClass($declaredClass);
                            $propTemplateNames = array_keys($propTemplates);
                            if ($propTemplateNames !== [] && \count($propType->genericTypes) === \count($propTemplateNames)) {
                                $isIdentity = true;
                                foreach ($propTemplateNames as $tIdx => $tName) {
                                    if (
                                        ! isset($propType->genericTypes[$tIdx])
                                        || ! ($propType->genericTypes[$tIdx] instanceof IdentifierTypeNode)
                                        || $propType->genericTypes[$tIdx]->name !== $tName
                                        || ! isset($classTemplates[$tName])
                                    ) {
                                        $isIdentity = false;

                                        break;
                                    }
                                }
                                if ($isIdentity) {
                                    $identityClass = $declaredClass;
                                    $identityTemplateNames = $propTemplateNames;
                                }
                            }
                        }

                        $plan[] = [
                            'prop' => $prop,
                            'type' => $propType,
                            'hasHooks' => \PHP_VERSION_ID >= 80400 && $prop->hasHooks(),
                            'identityClass' => $identityClass,
                            'identityTemplateNames' => $identityTemplateNames,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        if ($plan === []) {
            self::$noPropagationClasses[$className] = true;
        }

        return self::$propagationPlanCache[$className] = $plan;
    }

    /**
     * Checks (and caches) whether a concrete runtime property class preserves the template names
     * of a declared class or interface 1:1 with no concrete inherited overrides or remappings.
     *
     * @param list<string> $templateNames
     */
    private static function isIdentityPropClass(string $concreteClass, string $declaredClass, array $templateNames): bool
    {
        if (isset(self::$identityPropClassCache[$concreteClass][$declaredClass])) {
            return self::$identityPropClassCache[$concreteClass][$declaredClass];
        }

        if ($concreteClass === $declaredClass) {
            return self::$identityPropClassCache[$concreteClass][$declaredClass] = true;
        }

        if (! is_a($concreteClass, $declaredClass, true)) {
            return self::$identityPropClassCache[$concreteClass][$declaredClass] = false;
        }

        if (self::getClassInheritedBindings($concreteClass) !== []) {
            return self::$identityPropClassCache[$concreteClass][$declaredClass] = false;
        }

        if (self::getDeclaredClassTemplateNames($concreteClass) !== $templateNames) {
            return self::$identityPropClassCache[$concreteClass][$declaredClass] = false;
        }

        $rawMappings = self::$classInheritedRawMappingsCache[$concreteClass] ?? [];
        foreach ($templateNames as $tName) {
            if (isset($rawMappings[$tName])) {
                $mapped = $rawMappings[$tName];
                if (! ($mapped instanceof IdentifierTypeNode) || $mapped->name !== $tName) {
                    return self::$identityPropClassCache[$concreteClass][$declaredClass] = false;
                }
            }
        }

        return self::$identityPropClassCache[$concreteClass][$declaredClass] = true;
    }

    /**
     * O(1) guard ensuring an instance has propagated its current bindings to generic properties.
     *
     * @param array<string, TypeNode> $bindings
     */
    public static function ensurePropagatedFast(object $instance, array $bindings): void
    {
        if ($bindings === [] || isset(self::$noPropagationClasses[$instance::class])) {
            return;
        }

        if (
            \TypePHP\Internal\RuntimeTypeChecker::$inlinePropertiesEnabled
            && self::$propagatedBindingsCache !== null
            && (self::$propagatedBindingsCache[$instance]['bindings'] ?? null) === $bindings
        ) {
            return;
        }

        self::propagateBindingsIfNeeded($instance, $bindings);
    }

    /**
     * @param array<string, TypeNode> $instanceBindings
     */
    private static function propagateBindingsIfNeeded(object $instance, array $instanceBindings): void
    {
        if ($instanceBindings === [] || isset(self::$noPropagationClasses[$instance::class])) {
            return;
        }

        self::$propagatedBindingsCache ??= new WeakMap();
        $cached = self::$propagatedBindingsCache[$instance] ?? null;
        if (
            $cached !== null
            && $cached['bindings'] === $instanceBindings
            && \TypePHP\Internal\RuntimeTypeChecker::$inlinePropertiesEnabled
        ) {
            return;
        }

        $plan = self::propagationPlan($instance::class);
        if ($plan === []) {
            return;
        }

        $checkedLazy = false;
        if ($cached === null && \PHP_VERSION_ID >= 80400) {
            $className = $instance::class;
            $refClass = self::$refClassCache[$className] ??= new \ReflectionClass($className);
            if ($refClass->isUninitializedLazyObject($instance)) {
                return;
            }
            $checkedLazy = true;
        }

        if ($cached !== null && $cached['bindings'] === $instanceBindings) {
            $allSameProps = true;
            foreach ($plan as $idx => $entry) {
                $prop = $entry['prop'];
                if ((\PHP_VERSION_ID >= 80400 && $prop->isLazy($instance)) || ! $prop->isInitialized($instance)) {
                    $propId = -1;
                } else {
                    $val = $entry['hasHooks'] ? $prop->getRawValue($instance) : $prop->getValue($instance);
                    $propId = \is_object($val) ? spl_object_id($val) : 0;
                }

                if (($cached['propIds'][$idx] ?? null) !== $propId) {
                    $allSameProps = false;

                    break;
                }
            }

            if ($allSameProps) {
                return;
            }
        }

        self::propagateBindingsToInstanceProperties($instance, $instanceBindings, $plan, $checkedLazy);
    }

    /**
     * @param array<string, TypeNode>|null $instanceBindings
     * @param list<array{prop: \ReflectionProperty, type: GenericTypeNode, hasHooks: bool, identityClass: ?string, identityTemplateNames: list<string>}>|null $plan
     */
    private static function propagateBindingsToInstanceProperties(
        object $instance,
        ?array $instanceBindings = null,
        ?array $plan = null,
        bool $skipLazyCheck = false
    ): void {
        if ($instanceBindings === null) {
            if (self::$instanceTemplateBindings === null || ! isset(self::$instanceTemplateBindings[$instance])) {
                return;
            }
            $instanceBindings = self::$instanceTemplateBindings[$instance];
        }

        if ($instanceBindings === []) {
            return;
        }

        $plan ??= self::propagationPlan($instance::class);
        if ($plan === []) {
            return;
        }

        $oid = spl_object_id($instance);
        if (isset(self::$propagationStack[$oid])) {
            return;
        }
        self::$propagationStack[$oid] = true;

        $propIds = [];
        $hasUninitialized = false;

        try {
            $className = $instance::class;

            if (! $skipLazyCheck && \PHP_VERSION_ID >= 80400) {
                $refClass = self::$refClassCache[$className] ??= new \ReflectionClass($className);
                if ($refClass->isUninitializedLazyObject($instance)) {
                    return;
                }
            }

            $bindingsSig = null;

            foreach ($plan as $idx => $entry) {
                $prop = $entry['prop'];

                if (\PHP_VERSION_ID >= 80400 && $prop->isLazy($instance)) {
                    $propIds[] = -1;
                    $hasUninitialized = true;

                    continue;
                }

                if (! $prop->isInitialized($instance)) {
                    $propIds[] = -1;
                    $hasUninitialized = true;

                    continue;
                }

                $propVal = $entry['hasHooks'] ? $prop->getRawValue($instance) : $prop->getValue($instance);
                if (! \is_object($propVal)) {
                    $propIds[] = 0;

                    continue;
                }

                $propIds[] = spl_object_id($propVal);

                if (
                    $entry['identityClass'] !== null
                    && isset(self::$propagatedPropTypeCache[$className][$idx])
                    && self::$instanceTemplateBindings !== null
                    && (self::$instanceTemplateBindings[$propVal] ?? null) === $instanceBindings
                    && self::$generatorInferredCallFrames === []
                    && (! isset(self::$fallbackBoundClasses[$propVal::class]) || self::$fallbackBoundTemplates === null || ! isset(self::$fallbackBoundTemplates[$propVal]))
                    && self::isIdentityPropClass($propVal::class, $entry['identityClass'], $entry['identityTemplateNames'])
                ) {
                    $allBound = true;
                    foreach ($entry['identityTemplateNames'] as $tName) {
                        if (! isset($instanceBindings[$tName])) {
                            $allBound = false;

                            break;
                        }
                    }

                    if ($allBound) {
                        if (! isset(self::$noPropagationClasses[$propVal::class])) {
                            self::ensurePropagatedFast($propVal, $instanceBindings);
                        }

                        continue;
                    }
                }

                if ($bindingsSig === null) {
                    $bindingsSig = '';
                    foreach ($instanceBindings as $k => $v) {
                        $bindingsSig .= $k . '=' . ($v instanceof IdentifierTypeNode ? $v->name : (string) $v) . '|';
                    }
                }

                if (isset(self::$propagatedPropTypeCache[$className][$idx]) && \array_key_exists($bindingsSig, self::$propagatedPropTypeCache[$className][$idx])) {
                    $resolvedPropType = self::$propagatedPropTypeCache[$className][$idx][$bindingsSig];
                } else {
                    $resolvedPropType = null;
                    if (DocblockParser::typeReferencesTemplate($entry['type'], $instanceBindings)) {
                        $sub = TemplateSubstitutor::substitute($entry['type'], $instanceBindings);
                        if ($sub instanceof GenericTypeNode) {
                            $resolvedPropType = $sub;
                        }
                    }
                    self::$propagatedPropTypeCache[$className][$idx][$bindingsSig] = $resolvedPropType;
                }

                if ($resolvedPropType !== null) {
                    self::bindInstanceFromNode($propVal, $resolvedPropType, forceBind: false, refineOnly: true);
                }
            }

            if (! $hasUninitialized) {
                self::$propagatedBindingsCache ??= new WeakMap();
                self::$propagatedBindingsCache[$instance] = [
                    'bindings' => $instanceBindings,
                    'propIds' => $propIds,
                ];
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        } finally {
            unset(self::$propagationStack[$oid]);
        }
    }

    /**
     * Resolves hierarchy templates and variances by class name, skipping reflection entirely on a cache hit.
     *
     * @return array{0: array<string, TemplateTagValueNode>, 1: array<string, string>}
     */
    private static function hierarchyTemplatesForClass(string $className): array
    {
        if (isset(self::$classHierarchyTemplatesCache[$className])) {
            return self::$classHierarchyTemplatesCache[$className];
        }

        /** @var class-string<object> $className */
        return self::collectHierarchyTemplatesAndVariances(new \ReflectionClass($className));
    }

    /**
     * @param \ReflectionClass<object> $ref
     *
     * @return array{0: array<string, TemplateTagValueNode>, 1: array<string, string>}
     */
    private static function collectHierarchyTemplatesAndVariances(\ReflectionClass $ref): array
    {
        $className = $ref->getName();
        if (isset(self::$classHierarchyTemplatesCache[$className])) {
            return self::$classHierarchyTemplatesCache[$className];
        }

        $classHierarchy = HierarchyResolver::getClassHierarchy($ref);
        $templates = [];
        $classVariances = [];

        foreach ($classHierarchy as $hierClass) {
            $hierClassName = $hierClass->getName();
            $stubDoc = StubManager::getClassDoc($hierClassName);
            $classDoc = $stubDoc ?? $hierClass->getDocComment();

            if ($classDoc === false || $classDoc === null) {
                continue;
            }

            $classPhpDocNode = DocblockExtractor::parseDocString($classDoc);
            $hierTemplates = DocblockExtractor::extractTemplates($classPhpDocNode);
            $hierVariances = DocblockExtractor::extractTemplateVariances($classPhpDocNode);

            foreach ($hierTemplates as $tName => $tagNode) {
                if (! isset($templates[$tName])) {
                    if ($tagNode->bound !== null || $tagNode->default !== null) {
                        $tagNode = new TemplateTagValueNode(
                            $tagNode->name,
                            $tagNode->bound !== null ? SpecialTypeResolver::resolve($tagNode->bound, $hierClass) : null,
                            $tagNode->description,
                            $tagNode->default !== null ? SpecialTypeResolver::resolve($tagNode->default, $hierClass) : null
                        );
                    }

                    $templates[$tName] = $tagNode;
                    $classVariances[$tName] = match ($hierVariances[$tName] ?? 'invariant') {
                        'covariant' => GenericTypeNode::VARIANCE_COVARIANT,
                        'contravariant' => GenericTypeNode::VARIANCE_CONTRAVARIANT,
                        default => GenericTypeNode::VARIANCE_INVARIANT,
                    };
                }
            }
        }

        return self::$classHierarchyTemplatesCache[$className] = [$templates, $classVariances];
    }

    /**
     * Returns the positional declared variances of a class, memoized so recursive variance
     * checks never construct reflection for a class already resolved.
     *
     * @return list<string>
     */
    private static function declaredVarianceList(string $className): array
    {
        if (isset(self::$declaredVarianceListCache[$className])) {
            return self::$declaredVarianceListCache[$className];
        }

        $variances = [];
        if (class_exists($className, false) || class_exists($className) || interface_exists($className)) {
            try {
                [, $classVariances] = self::hierarchyTemplatesForClass($className);
                $variances = array_values($classVariances);
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }
        }

        return self::$declaredVarianceListCache[$className] = $variances;
    }

    /**
     * Returns the usable declared template defaults of a class, memoized so the common
     * "no defaults" case costs neither reflection nor a hierarchy walk.
     *
     * @return array<string, TypeNode>
     */
    private static function classTemplateDefaults(string $className): array
    {
        if (isset(self::$classTemplateDefaultsCache[$className])) {
            return self::$classTemplateDefaultsCache[$className];
        }

        $defaults = [];

        try {
            [$hierarchyTemplates] = self::hierarchyTemplatesForClass($className);
            foreach ($hierarchyTemplates as $tName => $templateTag) {
                if ($templateTag->default !== null && ! self::isUnspecializedDefault($templateTag)) {
                    $defaults[$tName] = $templateTag->default;
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection errors
        }

        return self::$classTemplateDefaultsCache[$className] = $defaults;
    }

    /**
     * Widens template bindings on a cloned instance when the enclosing method's @return contract
     * widens class templates with method-level templates (e.g. @return self<E|NE> or ImmutableMap<K|NK, V|NV>).
     *
     * @param array<string, TypeNode> $bindings
     *
     * @return array<string, TypeNode>
     */
    private static function widenClonedBindingsFromActiveCall(object $target, array $bindings): array
    {
        if (self::$activeCallOrder === []) {
            return $bindings;
        }

        $activeFunction = end(self::$activeCallOrder);
        if ($activeFunction === false) {
            return $bindings;
        }

        $topFrame = self::$topCallFrame[$activeFunction] ?? null;
        if ($topFrame === null || $topFrame === []) {
            return $bindings;
        }

        $contract = DocblockParser::parse($activeFunction);
        $returnTypeNode = $contract['return'] ?? null;
        if (! ($returnTypeNode instanceof GenericTypeNode)) {
            return $bindings;
        }

        $targetClass = $target::class;
        $targetTemplates = DocblockParser::parseClassTemplates($targetClass);
        if ($targetTemplates === []) {
            return $bindings;
        }

        $returnBaseClass = (string) $returnTypeNode->type;
        if (isset(self::CONTEXT_SELF_REFERENCES[strtolower($returnBaseClass)]) && str_contains($activeFunction, '::')) {
            $returnBaseClass = explode('::', $activeFunction, 2)[0];
        }

        $returnTemplateNames = array_keys(DocblockParser::parseClassTemplates($returnBaseClass));
        $targetTemplateNames = array_keys($targetTemplates);
        $activeThis = self::$topCallThis[$activeFunction] ?? null;
        $thisBindings = $activeThis !== null ? self::getBoundTemplatesForInstance($activeThis) : [];
        $combinedBindings = [...$thisBindings, ...$bindings, ...$topFrame];
        $changed = false;
        $isReturnBaseInstance = is_a($target, $returnBaseClass);

        foreach ($returnTypeNode->genericTypes as $idx => $gtNode) {
            if (! DocblockParser::typeReferencesTemplate($gtNode, $topFrame)) {
                continue;
            }

            $tName = null;
            if (isset($returnTemplateNames[$idx]) && isset($targetTemplates[$returnTemplateNames[$idx]])) {
                $tName = $returnTemplateNames[$idx];
            } elseif ($isReturnBaseInstance && \count($targetTemplateNames) === \count($returnTypeNode->genericTypes) && isset($targetTemplateNames[$idx])) {
                $tName = $targetTemplateNames[$idx];
            }

            if ($tName === null) {
                continue;
            }

            $widenedNode = TemplateSubstitutor::substitute($gtNode, $combinedBindings);

            if (DocblockParser::typeReferencesTemplate($widenedNode, array_fill_keys($returnTemplateNames, true))) {
                continue;
            }

            $templateTag = $targetTemplates[$tName];

            if ($templateTag->bound !== null) {
                if (! self::checkVariance($widenedNode, $templateTag->bound, GenericTypeNode::VARIANCE_COVARIANT)) {
                    continue;
                }
            }

            $bindings[$tName] = $widenedNode;
            $changed = true;
        }

        if ($changed) {
            self::$cloneWidenedInstances ??= new WeakMap();
            self::$cloneWidenedInstances[$target] = true;

            $rawMappings = self::$classInheritedRawMappingsCache[$targetClass] ?? [];
            foreach ($rawMappings as $rawTName => $rawNode) {
                if (DocblockParser::typeReferencesTemplate($rawNode, $bindings)) {
                    $bindings[$rawTName] = TemplateSubstitutor::substitute($rawNode, $bindings);
                }
            }
        }

        return $bindings;
    }

    /**
     * Synchronizes a bound template across the concrete instance's inherited raw
     * template mappings in both directions:
     * - Reverse: parent/interface template -> concrete class's declared templates (e.g. V -> E)
     * - Forward: updated templates -> any derived ancestor/sibling templates (e.g. L -> M)
     *
     * @param array<string, TypeNode> $bindings
     */
    private static function syncMappedTemplateBindings(
        object $instance,
        array &$bindings,
        string $templateName,
        TypeNode $boundNode,
        bool $isFallback,
        bool $allowOverwriteExisting
    ): void {
        $actualClass = $instance::class;
        $rawMappings = self::$classInheritedRawMappingsCache[$actualClass] ?? [];
        if ($rawMappings === []) {
            return;
        }

        /** @var list<string> $updatedNames */
        $updatedNames = [$templateName];

        if (isset($rawMappings[$templateName])) {
            $declaredList = self::getDeclaredClassTemplateNames($actualClass);
            if ($declaredList !== []) {
                $declaredSet = array_fill_keys($declaredList, true);
                /** @var array<string, TypeNode> $reverseExtracted */
                $reverseExtracted = [];
                self::extractReverseTemplateBindings($rawMappings[$templateName], $boundNode, $declaredSet, $reverseExtracted);

                foreach ($reverseExtracted as $childTName => $childTypeNode) {
                    if ($childTName === $templateName) {
                        continue;
                    }

                    $canWrite = ! isset($bindings[$childTName])
                        || $allowOverwriteExisting
                        || self::isFallbackBound($instance, $childTName)
                        || self::isUnspecializedType($bindings[$childTName]);

                    if ($canWrite) {
                        $bindings[$childTName] = $childTypeNode;
                        if ($isFallback) {
                            self::markFallbackBound($instance, $childTName);
                        } else {
                            self::clearFallbackBound($instance, $childTName);
                        }
                        $updatedNames[] = $childTName;
                    }
                }
            }
        }

        $updatedSet = array_fill_keys($updatedNames, true);
        foreach ($rawMappings as $tName => $rawNode) {
            if (isset($updatedSet[$tName])) {
                continue;
            }

            if (DocblockParser::typeReferencesTemplate($rawNode, $updatedSet)) {
                $bindings[$tName] = TemplateSubstitutor::substitute($rawNode, $bindings);
                if ($isFallback) {
                    self::markFallbackBound($instance, $tName);
                } elseif ($allowOverwriteExisting) {
                    self::clearFallbackBound($instance, $tName);
                }
            }
        }
    }

    /**
     * Extracts concrete child template bindings from an ancestor mapping pattern
     * (handles both direct renames like V -> E and structural wrappers like V -> list<E>).
     *
     * @param array<string, true> $declaredSet
     * @param array<string, TypeNode> $extracted
     */
    private static function extractReverseTemplateBindings(
        TypeNode $pattern,
        TypeNode $concrete,
        array $declaredSet,
        array &$extracted
    ): void {
        if ($pattern instanceof IdentifierTypeNode) {
            if (isset($declaredSet[$pattern->name]) && ! isset($extracted[$pattern->name])) {
                $extracted[$pattern->name] = $concrete;
            }

            return;
        }

        if ($pattern instanceof ArrayTypeNode && $concrete instanceof ArrayTypeNode) {
            self::extractReverseTemplateBindings($pattern->type, $concrete->type, $declaredSet, $extracted);

            return;
        }

        if ($pattern instanceof NullableTypeNode && $concrete instanceof NullableTypeNode) {
            self::extractReverseTemplateBindings($pattern->type, $concrete->type, $declaredSet, $extracted);

            return;
        }

        if (
            $pattern instanceof GenericTypeNode
            && $concrete instanceof GenericTypeNode
            && strtolower((string) $pattern->type) === strtolower((string) $concrete->type)
        ) {
            foreach ($pattern->genericTypes as $idx => $pArg) {
                if (isset($concrete->genericTypes[$idx])) {
                    self::extractReverseTemplateBindings($pArg, $concrete->genericTypes[$idx], $declaredSet, $extracted);
                }
            }
        }
    }

    /**
     * @param array<string, string> $classVariances
     * @param array<string, TypeNode> $candidateBindings
     */
    private static function bindSingleTemplateArgument(
        object $instance,
        string $className,
        TypeNode $expectedTypeNode,
        string $usageVariance,
        TemplateTagValueNode $templateTag,
        array $classVariances,
        string $context,
        bool $forceBind,
        array $candidateBindings = [],
        bool $refineOnly = false,
        bool $symbolPreVerified = false,
        bool $boundPreVerified = false,
        bool $allowBoundSpecialization = false
    ): ?ErrorMessage {
        if (! $symbolPreVerified) {
            if ($expectedTypeNode instanceof IdentifierTypeNode) {
                if (str_contains($expectedTypeNode->name, '::')) {
                    $targetClass = explode('::', $expectedTypeNode->name, 2)[0];
                    if (! self::isRealTypeSymbol($targetClass)) {
                        return null;
                    }
                } else {
                    $isBuiltIn = SpecialTypeResolver::isBuiltInTypeKeyword($expectedTypeNode->name);
                    $isRealType = self::isRealTypeSymbol($expectedTypeNode->name);

                    if (! $isBuiltIn && ! $isRealType) {
                        return null;
                    }
                }
            } elseif ($expectedTypeNode instanceof ConstTypeNode && $expectedTypeNode->constExpr instanceof ConstFetchNode && $expectedTypeNode->constExpr->className !== '') {
                if (! self::isRealTypeSymbol($expectedTypeNode->constExpr->className)) {
                    return null;
                }
            }
        }

        $isWildcardOrMixed = ($expectedTypeNode instanceof IdentifierTypeNode && ($expectedTypeNode->name === '*' || strtolower($expectedTypeNode->name) === 'mixed'));

        if (! $boundPreVerified && $templateTag->bound !== null && ! $isWildcardOrMixed) {
            $boundNode = $templateTag->bound;
            $allBindings = [...$candidateBindings, $templateTag->name => $expectedTypeNode];
            if (self::isFBounded($templateTag, $className) || DocblockParser::typeReferencesTemplate($boundNode, $allBindings)) {
                $boundNode = TemplateSubstitutor::substitute($boundNode, $allBindings);
            }

            $satisfiesBound = self::checkVariance($expectedTypeNode, $boundNode, GenericTypeNode::VARIANCE_COVARIANT);

            if (! $satisfiesBound) {
                $contextPrefix = $context !== '' ? (str_ends_with($context, ':') ? $context . ' ' : $context . ' ') : ' ';

                return ErrorFactory::createError(
                    $contextPrefix . "Generic type argument {$expectedTypeNode} does not satisfy upper bound {$boundNode} of template {$templateTag->name} in {$className}"
                );
            }
        }

        self::$instanceTemplateBindings ??= new WeakMap();

        if (self::$generatorInferredCallFrames !== [] && self::$activeCallOrder !== []) {
            $activeFunc = end(self::$activeCallOrder);
            if ($activeFunc !== false && isset(self::$generatorInferredCallFrames[$activeFunc])) {
                self::markGeneratorInferred($instance);
            }
        }

        $declaredVariance = $classVariances[$templateTag->name] ?? GenericTypeNode::VARIANCE_INVARIANT;
        $isReturnContext = str_contains($context, 'Return value');
        $strictInvariance = \TypePHP\Internal\RuntimeTypeChecker::$strictReturnGenericInvariance;

        $variance = match (true) {
            $usageVariance === GenericTypeNode::VARIANCE_BIVARIANT => GenericTypeNode::VARIANCE_BIVARIANT,
            self::$forceInvariantBinding => GenericTypeNode::VARIANCE_INVARIANT,
            $usageVariance !== GenericTypeNode::VARIANCE_INVARIANT => $usageVariance,
            $declaredVariance === GenericTypeNode::VARIANCE_CONTRAVARIANT => GenericTypeNode::VARIANCE_CONTRAVARIANT,
            $isReturnContext && ! $strictInvariance => GenericTypeNode::VARIANCE_COVARIANT,
            default => $declaredVariance,
        };

        $templateName = $templateTag->name;
        $existingBindings = self::$instanceTemplateBindings[$instance] ?? [];

        if (isset($existingBindings[$templateName])) {
            $existingTypeNode = $existingBindings[$templateName];
            $valid = self::checkVariance($existingTypeNode, $expectedTypeNode, $variance);

            if ($valid) {
                $isParamContext = str_contains($context, 'Argument ');
                if (! $isWildcardOrMixed && ! $refineOnly && ! $isParamContext && self::isFallbackBound($instance, $templateName)) {
                    $bindings = self::$instanceTemplateBindings[$instance] ?? [];
                    $bindings[$templateName] = $expectedTypeNode;
                    self::syncMappedTemplateBindings($instance, $bindings, $templateName, $expectedTypeNode, false, true);
                    self::$instanceTemplateBindings ??= new WeakMap();
                    self::$instanceTemplateBindings[$instance] = $bindings;
                    self::invalidateInstanceCaches($instance);
                    self::clearFallbackBound($instance, $templateName);
                    self::markExplicitBound($instance, $templateName);
                }
            } else {
                if (($forceBind && ! $refineOnly) || ($isReturnContext && self::isGeneratorInferred($instance))) {
                    $bindings = self::$instanceTemplateBindings[$instance] ?? [];
                    $bindings[$templateName] = $expectedTypeNode;
                    self::syncMappedTemplateBindings($instance, $bindings, $templateName, $expectedTypeNode, $isWildcardOrMixed, ! $isWildcardOrMixed && ! $refineOnly);

                    self::$instanceTemplateBindings ??= new WeakMap();
                    self::$instanceTemplateBindings[$instance] = $bindings;
                    self::invalidateInstanceCaches($instance);
                    self::clearFallbackBound($instance, $templateName);
                    if (! $isWildcardOrMixed) {
                        self::markExplicitBound($instance, $templateName);
                    }

                    if ($isReturnContext && self::isGeneratorInferred($instance)) {
                        self::propagateGeneratorRefinementToProperties($instance, $templateName, $expectedTypeNode);
                    }

                    return null;
                }

                $allowInheritedUnionBound = $allowBoundSpecialization
                    && $existingTypeNode instanceof UnionTypeNode
                    && $templateTag->bound !== null
                    && self::matchesBoundOrDefault($existingTypeNode, $templateTag->bound);

                $isFallbackOrUnspecialized = self::isUnspecializedType($existingTypeNode)
                    || self::isFallbackBound($instance, $templateName)
                    || $allowInheritedUnionBound;

                if (self::checkVariance($expectedTypeNode, $existingTypeNode, GenericTypeNode::VARIANCE_COVARIANT)) {
                    if (
                        self::$cloneWidenedInstances !== null
                        && isset(self::$cloneWidenedInstances[$instance])
                        && str_starts_with($context, 'Variable $')
                    ) {
                        return null;
                    }

                    if ($isFallbackOrUnspecialized || ($isReturnContext && ! $strictInvariance)) {
                        $bindings = self::$instanceTemplateBindings[$instance] ?? [];
                        $bindings[$templateName] = $expectedTypeNode;
                        self::syncMappedTemplateBindings($instance, $bindings, $templateName, $expectedTypeNode, $isWildcardOrMixed, ! $isWildcardOrMixed);

                        self::$instanceTemplateBindings ??= new WeakMap();
                        self::$instanceTemplateBindings[$instance] = $bindings;
                        self::invalidateInstanceCaches($instance);
                        self::clearFallbackBound($instance, $templateName);
                        if (! $isWildcardOrMixed) {
                            self::markExplicitBound($instance, $templateName);
                        }

                        return null;
                    }
                }

                if ($isReturnContext) {
                    $isWrapping = ($expectedTypeNode instanceof ArrayTypeNode)
                        && self::checkVariance($expectedTypeNode->type, $existingTypeNode, GenericTypeNode::VARIANCE_COVARIANT);

                    $isUnwrapping = ($existingTypeNode instanceof ArrayTypeNode)
                        && self::checkVariance($expectedTypeNode, $existingTypeNode->type, GenericTypeNode::VARIANCE_COVARIANT);

                    if ($isWrapping || $isUnwrapping) {
                        $bindings = self::$instanceTemplateBindings[$instance] ?? [];
                        $bindings[$templateName] = $expectedTypeNode;
                        self::syncMappedTemplateBindings($instance, $bindings, $templateName, $expectedTypeNode, $isWildcardOrMixed, ! $isWildcardOrMixed);
                        self::$instanceTemplateBindings ??= new WeakMap();
                        self::$instanceTemplateBindings[$instance] = $bindings;
                        self::invalidateInstanceCaches($instance);
                        self::clearFallbackBound($instance, $templateName);
                        if (! $isWildcardOrMixed) {
                            self::markExplicitBound($instance, $templateName);
                        }

                        return null;
                    }
                }

                if (
                    $existingTypeNode instanceof IdentifierTypeNode
                    && ($existingTypeNode->name === 'list' || $existingTypeNode->name === 'array')
                    && self::isSpecializedCollectionType($expectedTypeNode)
                    && self::verifyShallowCollectionRefinement($instance, $templateName, $existingTypeNode->name, $expectedTypeNode, $existingBindings)
                ) {
                    $bindings = self::$instanceTemplateBindings[$instance] ?? [];
                    $bindings[$templateName] = $expectedTypeNode;
                    self::syncMappedTemplateBindings($instance, $bindings, $templateName, $expectedTypeNode, false, true);
                    self::$instanceTemplateBindings ??= new WeakMap();
                    self::$instanceTemplateBindings[$instance] = $bindings;
                    self::invalidateInstanceCaches($instance);
                    self::clearFallbackBound($instance, $templateName);
                    self::markExplicitBound($instance, $templateName);

                    return null;
                }

                if (
                    $isReturnContext
                    && $existingTypeNode instanceof IdentifierTypeNode
                    && ! self::isExplicitlyBound($instance, $templateName)
                    && \in_array($existingTypeNode->name, ['int', 'string', 'float', 'bool'], true)
                    && self::checkVariance($expectedTypeNode, $existingTypeNode, GenericTypeNode::VARIANCE_COVARIANT)
                    && self::verifyShallowCollectionRefinement($instance, $templateName, $existingTypeNode->name, $expectedTypeNode, $existingBindings, true)
                ) {
                    $bindings = self::$instanceTemplateBindings[$instance] ?? [];
                    $bindings[$templateName] = $expectedTypeNode;
                    self::syncMappedTemplateBindings($instance, $bindings, $templateName, $expectedTypeNode, false, true);
                    self::$instanceTemplateBindings ??= new WeakMap();
                    self::$instanceTemplateBindings[$instance] = $bindings;
                    self::invalidateInstanceCaches($instance);
                    self::clearFallbackBound($instance, $templateName);
                    self::markExplicitBound($instance, $templateName);

                    return null;
                }

                $contextPrefix = $context !== '' ? (str_ends_with($context, ':') ? $context . ' ' : $context . ' ') : ' ';

                return ErrorFactory::createError(
                    $contextPrefix . "expects {$className}<{$variance} {$expectedTypeNode}>, but {$className}<{$existingTypeNode}> was given"
                );
            }
        }

        if (($forceBind && ! $refineOnly) || ! isset($existingBindings[$templateName])) {
            $map = self::$instanceTemplateBindings ??= new WeakMap();

            $bindings = $map[$instance] ?? [];
            $boundNode = $isWildcardOrMixed && $templateTag->bound !== null ? $templateTag->bound : $expectedTypeNode;

            if ($refineOnly && isset($existingBindings[$templateName])) {
                $existingTypeNode = $existingBindings[$templateName];
                $isRefinement = self::checkVariance($boundNode, $existingTypeNode, GenericTypeNode::VARIANCE_COVARIANT);

                if (! $isRefinement) {
                    return null;
                }
            }

            $bindings[$templateName] = $boundNode;
            if ($isWildcardOrMixed) {
                self::markFallbackBound($instance, $templateName);
            } else {
                self::clearFallbackBound($instance, $templateName);
                self::markExplicitBound($instance, $templateName);
            }

            self::syncMappedTemplateBindings(
                $instance,
                $bindings,
                $templateName,
                $boundNode,
                $isWildcardOrMixed,
                ! $isWildcardOrMixed && ! $refineOnly
            );

            $map[$instance] = $bindings;
            self::invalidateInstanceCaches($instance);
        }

        return null;
    }

    /**
     * Propagates a refined return-type template binding to any internal store properties of $instance
     * that were also initialized from the same Generator.
     */
    private static function propagateGeneratorRefinementToProperties(object $instance, string $templateName, TypeNode $expectedTypeNode): void
    {
        if (self::$instanceTemplateBindings === null) {
            return;
        }

        $map = self::$instanceTemplateBindings;

        try {
            $className = $instance::class;
            $ref = self::$refClassCache[$className] ??= new \ReflectionClass($className);
            foreach ($ref->getProperties() as $prop) {
                if ($prop->isStatic() || (\PHP_VERSION_ID >= 80400 && $prop->isVirtual()) || ! $prop->isInitialized($instance)) {
                    continue;
                }

                $propVal = (\PHP_VERSION_ID >= 80400 && $prop->hasHooks()) ? $prop->getRawValue($instance) : $prop->getValue($instance);
                if (! \is_object($propVal) || ! self::isGeneratorInferred($propVal)) {
                    continue;
                }

                $propBindings = $map[$propVal] ?? [];
                if (isset($propBindings[$templateName])) {
                    $propBindings[$templateName] = $expectedTypeNode;
                    $rawMappings = self::$classInheritedRawMappingsCache[$propVal::class] ?? [];
                    foreach ($rawMappings as $tName => $rawNode) {
                        if (DocblockParser::typeReferencesTemplate($rawNode, [$templateName => true])) {
                            $propBindings[$tName] = TemplateSubstitutor::substitute($rawNode, $propBindings);
                        }
                    }
                    $map[$propVal] = $propBindings;
                    self::invalidateInstanceCaches($propVal);
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }
    }

    /**
     * Checks if a type node contains unspecialized type placeholders (mixed, array-key, or *).
     */
    public static function isUnspecializedType(TypeNode $node): bool
    {
        if ($node instanceof IdentifierTypeNode) {
            $lower = strtolower($node->name);

            return $lower === 'mixed' || $lower === 'array-key' || $lower === '*';
        }

        if ($node instanceof ArrayTypeNode) {
            return self::isUnspecializedType($node->type);
        }

        if ($node instanceof GenericTypeNode) {
            foreach ($node->genericTypes as $gt) {
                if (self::isUnspecializedType($gt)) {
                    return true;
                }
            }
        }

        if ($node instanceof ArrayShapeNode) {
            foreach ($node->items as $item) {
                if (self::isUnspecializedType($item->valueType)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Recursively verifies variance across array shape elements.
     */
    private static function checkNestedArrayShapeVariance(
        ArrayShapeNode $existing,
        ArrayShapeNode $expected,
        string $variance
    ): bool {
        if (\count($existing->items) !== \count($expected->items)) {
            return false;
        }

        $existingItems = [];
        $autoIdx = 0;
        foreach ($existing->items as $item) {
            $key = self::extractShapeKey($item, $autoIdx);
            $existingItems[$key] = $item;
        }

        $expAutoIdx = 0;
        foreach ($expected->items as $expItem) {
            $key = self::extractShapeKey($expItem, $expAutoIdx);
            if (! isset($existingItems[$key])) {
                return false;
            }

            $exItem = $existingItems[$key];
            if ($exItem->optional !== $expItem->optional) {
                return false;
            }

            if (! self::checkVariance($exItem->valueType, $expItem->valueType, $variance)) {
                return false;
            }
        }

        return true;
    }

    private static function extractShapeKey(ArrayShapeItemNode $item, int &$autoIdx): string|int
    {
        if ($item->keyName instanceof ConstExprStringNode) {
            return $item->keyName->value;
        }

        if ($item->keyName instanceof ConstExprIntegerNode) {
            $key = (int) $item->keyName->value;
            $autoIdx = max($autoIdx, $key + 1);

            return $key;
        }

        if ($item->keyName instanceof IdentifierTypeNode) {
            return $item->keyName->name;
        }

        if ($item->keyName !== null) {
            return (string) $item->keyName;
        }

        $key = $autoIdx;
        $autoIdx++;

        return $key;
    }

    /**
     * Resolves and binds parent class (@extends), interface (@implements), and trait (@use) template mappings.
     * Respects Vendor Isolation by skipping docblocks from excluded vendor ancestor files unless stubbed.
     */
    public static function resolveInheritedTemplates(object $instance, string $targetClassName): void
    {
        if (self::$inheritedResolvedForInstance !== null && isset(self::$inheritedResolvedForInstance[$instance])) {
            return;
        }

        $actualClassName = $instance::class;
        self::$instanceTemplateBindings ??= new WeakMap();

        if (isset(self::$noInheritedBindingsClasses[$actualClassName])) {
            return;
        }

        if (! isset(self::$classInheritedBindingsCache[$actualClassName])) {
            $rawBindings = [];
            $fallbackKeys = [];
            $resolvedClassBindings = self::computeClassInheritedBindings($actualClassName, $rawBindings, $fallbackKeys);
            self::$classInheritedBindingsCache[$actualClassName] = $resolvedClassBindings;
            self::$classInheritedRawMappingsCache[$actualClassName] = $rawBindings;
            self::$classInheritedFallbackKeysCache[$actualClassName] = $fallbackKeys;
        }

        $cachedBindings = self::$classInheritedBindingsCache[$actualClassName];
        $rawMappings = self::$classInheritedRawMappingsCache[$actualClassName] ?? [];
        $inheritedFallbackKeys = self::$classInheritedFallbackKeysCache[$actualClassName] ?? [];
        $existing = self::$instanceTemplateBindings[$instance] ?? [];

        if ($cachedBindings === [] && $rawMappings === []) {
            self::$noInheritedBindingsClasses[$actualClassName] = true;

            return;
        }

        if ($existing === []) {
            if ($cachedBindings !== []) {
                self::$instanceTemplateBindings[$instance] = $cachedBindings;
                self::invalidateInstanceCaches($instance);
                foreach ($inheritedFallbackKeys as $fbName => $_) {
                    self::markFallbackBound($instance, $fbName);
                }
                foreach ($cachedBindings as $k => $_) {
                    if (! isset($inheritedFallbackKeys[$k])) {
                        self::markExplicitBound($instance, $k);
                    }
                }
            }

            self::$inheritedResolvedForInstance ??= new WeakMap();
            self::$inheritedResolvedForInstance[$instance] = true;

            return;
        }

        $specializedBindings = [];
        $newFallbackKeys = [];
        $existingFallbacks = self::getFallbackBoundTemplates($instance);
        foreach ($cachedBindings as $tName => $fallbackTypeNode) {
            $rawNode = $rawMappings[$tName] ?? $fallbackTypeNode;
            if (DocblockParser::typeReferencesTemplate($rawNode, $existing)) {
                $specializedBindings[$tName] = TemplateSubstitutor::substitute($rawNode, $existing);
                if ($existingFallbacks !== [] && DocblockParser::typeReferencesTemplate($rawNode, $existingFallbacks)) {
                    $newFallbackKeys[$tName] = true;
                }
            } else {
                if (isset($existing[$tName])) {
                    $specializedBindings[$tName] = $existing[$tName];
                } else {
                    $specializedBindings[$tName] = $fallbackTypeNode;
                    if (isset($inheritedFallbackKeys[$tName])) {
                        $newFallbackKeys[$tName] = true;
                    }
                }
            }
        }

        foreach ($rawMappings as $tName => $rawNode) {
            if (! isset($specializedBindings[$tName]) && DocblockParser::typeReferencesTemplate($rawNode, $existing)) {
                $specializedBindings[$tName] = TemplateSubstitutor::substitute($rawNode, $existing);
                if ($existingFallbacks !== [] && DocblockParser::typeReferencesTemplate($rawNode, $existingFallbacks)) {
                    $newFallbackKeys[$tName] = true;
                }
            }
        }

        $merged = [...$existing, ...$specializedBindings];
        if ($merged !== [] && $merged !== $existing) {
            self::$instanceTemplateBindings[$instance] = $merged;
            self::invalidateInstanceCaches($instance);
            foreach ($newFallbackKeys as $fbName => $_) {
                self::markFallbackBound($instance, $fbName);
            }
            foreach ($specializedBindings as $k => $_) {
                if (! isset($newFallbackKeys[$k]) && ! isset($existing[$k])) {
                    self::markExplicitBound($instance, $k);
                }
            }
        }

        self::$inheritedResolvedForInstance ??= new WeakMap();
        self::$inheritedResolvedForInstance[$instance] = true;
    }

    /**
     * @param array<string, TypeNode> $rawBindings
     * @param array<string, true> $fallbackKeys
     *
     * @return array<string, TypeNode>
     */
    private static function computeClassInheritedBindings(string $actualClassName, array &$rawBindings = [], array &$fallbackKeys = []): array
    {
        /** @var array<string, TypeNode> $bindings */
        $bindings = [];

        if (! class_exists($actualClassName, false) && ! class_exists($actualClassName) && ! interface_exists($actualClassName) && ! trait_exists($actualClassName)) {
            return [];
        }

        try {
            /** @var class-string<object> $actualClassName */
            $ref = new \ReflectionClass($actualClassName);
            $classHierarchy = HierarchyResolver::getClassHierarchy($ref);
            $rootDeclaredTemplates = array_fill_keys(self::getDeclaredClassTemplateNames($actualClassName), true);

            foreach ($classHierarchy as $hierClass) {
                $docsToInspect = self::collectDocsForClassHierarchyMember($hierClass);

                foreach ($docsToInspect as $rawDoc) {
                    $classPhpDocNode = DocblockExtractor::parseDocString($rawDoc);

                    $declaredTemplateNames = [];
                    foreach ($classPhpDocNode->getTags() as $tag) {
                        if ($tag->value instanceof TemplateTagValueNode) {
                            $declaredTemplateNames[$tag->value->name] = true;
                        }
                    }

                    $inheritedTags = DocblockExtractor::getInheritedTags($classPhpDocNode);

                    foreach ($inheritedTags as $inheritedTag) {
                        $genericTypeNode = $inheritedTag->type;
                        if ($genericTypeNode instanceof GenericTypeNode) {
                            self::collectInheritedGenericTagBindings(
                                $genericTypeNode,
                                $hierClass,
                                $declaredTemplateNames,
                                $actualClassName,
                                $bindings,
                                $rawBindings,
                                $rootDeclaredTemplates,
                                $fallbackKeys
                            );
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection or parsing errors
        }

        return $bindings;
    }

    /**
     * @param array<string, bool> $declaredTemplateNames
     * @param array<string, TypeNode> $bindings
     * @param array<string, TypeNode> $rawBindings
     * @param array<string, bool> $rootDeclaredTemplates
     * @param array<string, true> $fallbackKeys
     * @param \ReflectionClass<object> $hierClass
     */
    private static function collectInheritedGenericTagBindings(
        GenericTypeNode $genericTypeNode,
        \ReflectionClass $hierClass,
        array $declaredTemplateNames,
        string $actualClassName,
        array &$bindings,
        array &$rawBindings = [],
        array $rootDeclaredTemplates = [],
        array &$fallbackKeys = []
    ): void {
        $parentName = SpecialTypeResolver::resolveFqcn((string) $genericTypeNode->type, $hierClass);
        $isHierarchyMember = is_a($actualClassName, $parentName, true) || trait_exists($parentName);

        if (! ClassNameValidator::isValid($parentName) || ! $isHierarchyMember) {
            return;
        }

        if (! self::isRealTypeSymbol($parentName)) {
            return;
        }

        try {
            $stubDoc = StubManager::getClassDoc($parentName);
            /** @var class-string<object> $parentName */
            $parentRef = new \ReflectionClass($parentName);
            $parentDoc = $stubDoc ?? $parentRef->getDocComment();

            if ($parentDoc === false) {
                return;
            }

            $parentPhpDocNode = DocblockExtractor::parseDocString($parentDoc);
            $parentTemplateNames = array_keys(DocblockExtractor::extractTemplates($parentPhpDocNode));
            $parentTemplateNodes = array_values(DocblockExtractor::extractTemplates($parentPhpDocNode));
            $normalizedGenericTypes = self::normalizeGenericArguments($genericTypeNode->genericTypes, $parentTemplateNodes);
            $hierAliases = DocblockParser::parseClassAliases($hierClass->getName());

            $hierTemplates = DocblockParser::parseClassTemplates($hierClass->getName());
            if ($hierTemplates === []) {
                $hierDoc = StubManager::getClassDoc($hierClass->getName()) ?? $hierClass->getDocComment();
                if ($hierDoc !== false) {
                    $hierPhpDocNode = DocblockExtractor::parseDocString($hierDoc);
                    $hierTemplates = DocblockExtractor::extractTemplates($hierPhpDocNode);
                }
            }

            $hierFallbackBindings = [];
            foreach ($hierTemplates as $tName => $tTag) {
                $boundOrDef = $tTag->default ?? $tTag->bound;
                if ($boundOrDef !== null) {
                    $boundOrDef = SpecialTypeResolver::resolve($boundOrDef, $hierClass);
                }
                $hierFallbackBindings[$tName] = $boundOrDef ?? new IdentifierTypeNode('mixed');
            }

            foreach ($parentTemplateNames as $idx => $templateName) {
                if (isset($normalizedGenericTypes[$idx])) {
                    $usedFallback = false;
                    $typeArg = $normalizedGenericTypes[$idx];
                    if ($hierAliases !== []) {
                        $typeArg = DocblockParser::substituteAliases($typeArg, $hierAliases);
                    }
                    if ($rawBindings !== []) {
                        $subArg = TemplateSubstitutor::substitute($typeArg, $rawBindings);
                        if ($subArg !== $typeArg && $fallbackKeys !== [] && DocblockParser::typeReferencesTemplate($typeArg, $fallbackKeys)) {
                            $usedFallback = true;
                        }
                        $typeArg = $subArg;
                    } elseif ($bindings !== []) {
                        $subArg = TemplateSubstitutor::substitute($typeArg, $bindings);
                        if ($subArg !== $typeArg && $fallbackKeys !== [] && DocblockParser::typeReferencesTemplate($typeArg, $fallbackKeys)) {
                            $usedFallback = true;
                        }
                        $typeArg = $subArg;
                    }
                    $resolved = self::resolveTypeNodeAst($typeArg, $hierClass);

                    if ($resolved instanceof IdentifierTypeNode) {
                        if (str_contains($resolved->name, '::')) {
                            $targetClass = explode('::', $resolved->name, 2)[0];
                            if (! self::isRealTypeSymbol($targetClass)) {
                                continue;
                            }
                        } else {
                            $isBuiltIn = SpecialTypeResolver::isBuiltInTypeKeyword($resolved->name);
                            $isRealType = self::isRealTypeSymbol($resolved->name);

                            if (! $isBuiltIn && ! $isRealType && ! isset($declaredTemplateNames[$resolved->name]) && ! isset($rootDeclaredTemplates[$resolved->name])) {
                                continue;
                            }

                            if ((isset($declaredTemplateNames[$resolved->name]) || isset($rootDeclaredTemplates[$resolved->name])) && $resolved->name === $templateName) {
                                continue;
                            }
                        }
                    } elseif ($resolved instanceof ConstTypeNode && $resolved->constExpr instanceof ConstFetchNode && $resolved->constExpr->className !== '') {
                        if (! self::isRealTypeSymbol($resolved->constExpr->className)) {
                            continue;
                        }
                    }

                    if (isset($rootDeclaredTemplates[$templateName]) && DocblockParser::typeReferencesTemplate($resolved, $rootDeclaredTemplates)) {
                        continue;
                    }

                    $rawBindings[$templateName] ??= $resolved;

                    if (DocblockParser::typeReferencesTemplate($resolved, $rootDeclaredTemplates)) {
                        $boundOnlyFallbacks = [];
                        foreach ($rootDeclaredTemplates as $rootTName => $_) {
                            $rootTag = $hierTemplates[$rootTName] ?? null;
                            $boundOrDef = $rootTag !== null ? ($rootTag->default ?? $rootTag->bound) : null;
                            if ($boundOrDef !== null) {
                                $boundOnlyFallbacks[$rootTName] = SpecialTypeResolver::resolve($boundOrDef, $hierClass);
                            }
                        }

                        if (\count($boundOnlyFallbacks) === \count($rootDeclaredTemplates)) {
                            if (! isset($bindings[$templateName])) {
                                $bindings[$templateName] = TemplateSubstitutor::substitute($resolved, $boundOnlyFallbacks);
                                $fallbackKeys[$templateName] = true;
                            }
                        }

                        continue;
                    }

                    if (DocblockParser::typeReferencesTemplate($resolved, $declaredTemplateNames) && $hierFallbackBindings !== []) {
                        $resolved = TemplateSubstitutor::substitute($resolved, $hierFallbackBindings);
                        $usedFallback = true;
                    }

                    if (! isset($bindings[$templateName])) {
                        $bindings[$templateName] = $resolved;
                        if ($usedFallback) {
                            $fallbackKeys[$templateName] = true;
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore reflection errors
        }
    }

    /**
     * @param \ReflectionClass<object> $hierClass
     *
     * @return array<int, string>
     */
    private static function collectDocsForClassHierarchyMember(\ReflectionClass $hierClass): array
    {
        $docs = [];

        $stubDoc = StubManager::getClassDoc($hierClass->getName());
        $classDoc = $stubDoc ?? $hierClass->getDocComment();
        if ($classDoc !== false) {
            $docs[] = $classDoc;
        }

        foreach (SpecialTypeResolver::getClassTraitUseDocs($hierClass->getName()) as $tDoc) {
            $docs[] = $tDoc;
        }

        return $docs;
    }

    /**
     * Expands a `key-of<T>` or `value-of<T>` GenericTypeNode into its equivalent concrete TypeNode
     * (e.g. literal union for array shapes/enums/constants, key/value type for generic arrays/lists).
     */
    public static function expandKeyOrValueOf(GenericTypeNode $node): ?TypeNode
    {
        self::$expandedKeyOrValueOfCache ??= new WeakMap();
        if (isset(self::$expandedKeyOrValueOfCache[$node])) {
            $cached = self::$expandedKeyOrValueOfCache[$node];

            return $cached !== false ? $cached : null;
        }

        $base = strtolower((string) $node->type);
        $target = $node->genericTypes[0] ?? null;

        if ($target === null || ($base !== 'key-of' && $base !== 'value-of')) {
            self::$expandedKeyOrValueOfCache[$node] = false;

            return null;
        }

        $expanded = $base === 'key-of'
            ? self::expandKeyOfTarget($target)
            : self::expandValueOfTarget($target);

        self::$expandedKeyOrValueOfCache[$node] = $expanded ?? false;

        return $expanded;
    }

    private static function expandKeyOfTarget(TypeNode $target): ?TypeNode
    {
        while ($target instanceof NullableTypeNode) {
            $target = $target->type;
        }

        if ($target instanceof UnionTypeNode) {
            $parts = [];
            foreach ($target->types as $member) {
                $sub = self::expandKeyOfTarget($member);
                if ($sub === null) {
                    return null;
                }
                $parts[] = $sub;
            }

            return $parts !== [] ? TemplateSubstitutor::normalizeUnion($parts) : null;
        }

        if ($target instanceof ArrayShapeNode) {
            $keys = [];
            $autoIdx = 0;

            foreach ($target->items as $item) {
                $key = self::extractShapeKey($item, $autoIdx);
                $keys[] = \is_int($key)
                    ? new ConstTypeNode(new ConstExprIntegerNode((string) $key))
                    : new ConstTypeNode(new ConstExprStringNode($key, ConstExprStringNode::SINGLE_QUOTED));
            }

            if (! $target->sealed) {
                if ($target->unsealedType !== null && $target->unsealedType->keyType !== null) {
                    $keys[] = $target->unsealedType->keyType;
                } else {
                    $keys[] = $target->kind === ArrayShapeNode::KIND_LIST
                        ? (self::$intNode ??= new IdentifierTypeNode('int'))
                        : new IdentifierTypeNode('array-key');
                }
            }

            return $keys !== [] ? TemplateSubstitutor::normalizeUnion($keys) : new IdentifierTypeNode('never');
        }

        if ($target instanceof GenericTypeNode) {
            $base = strtolower((string) $target->type);

            if ($base === 'value-of') {
                $innerExpanded = self::expandKeyOrValueOf($target);

                return $innerExpanded !== null ? self::expandKeyOfTarget($innerExpanded) : null;
            }

            if ($base === 'list' || $base === 'non-empty-list' || $base === 'non-empty-array-list') {
                return self::$intNode ??= new IdentifierTypeNode('int');
            }

            if ($base === 'class-string-map') {
                $first = $target->genericTypes[0] ?? null;
                $bound = $first instanceof TemplateDeclarationTypeNode
                    ? $first->bound
                    : new IdentifierTypeNode('object');

                return new GenericTypeNode(new IdentifierTypeNode('class-string'), [$bound]);
            }

            if (\in_array($base, ['array', 'non-empty-array', 'iterable', 'traversable', 'generator', 'iterator'], true)) {
                if (\count($target->genericTypes) >= 2) {
                    $k = $target->genericTypes[0];

                    return $k instanceof TemplateDeclarationTypeNode ? $k->bound : $k;
                }

                return new IdentifierTypeNode('array-key');
            }

            return null;
        }

        if ($target instanceof ArrayTypeNode) {
            return new IdentifierTypeNode('array-key');
        }

        if ($target instanceof IdentifierTypeNode) {
            $name = $target->name;
            $lower = strtolower($name);

            if ($lower === 'list' || $lower === 'non-empty-list') {
                return self::$intNode ??= new IdentifierTypeNode('int');
            }

            if (\in_array($lower, ['array', 'non-empty-array', 'iterable', 'traversable', 'generator', 'iterator', 'mixed'], true)) {
                return new IdentifierTypeNode('array-key');
            }

            if (str_contains($name, '::')) {
                [$fqcn, $constName] = explode('::', $name, 2);

                return self::expandConstantArrayKeys($fqcn, $constName);
            }

            if (ClassNameValidator::isValid($name) && enum_exists($name) && is_subclass_of($name, \UnitEnum::class)) {
                $keys = [];
                foreach ($name::cases() as $case) {
                    $keys[] = new ConstTypeNode(new ConstExprStringNode($case->name, ConstExprStringNode::SINGLE_QUOTED));
                }

                return $keys !== [] ? TemplateSubstitutor::normalizeUnion($keys) : new IdentifierTypeNode('never');
            }

            if (\defined($name)) {
                return self::expandConstantArrayKeys('', $name);
            }

            return null;
        }

        if ($target instanceof ConstTypeNode && $target->constExpr instanceof ConstFetchNode) {
            return self::expandConstantArrayKeys($target->constExpr->className, $target->constExpr->name);
        }

        return null;
    }

    private static function expandValueOfTarget(TypeNode $target): ?TypeNode
    {
        while ($target instanceof NullableTypeNode) {
            $target = $target->type;
        }

        if ($target instanceof UnionTypeNode) {
            $parts = [];
            foreach ($target->types as $member) {
                $sub = self::expandValueOfTarget($member);
                if ($sub === null) {
                    return null;
                }
                $parts[] = $sub;
            }

            return $parts !== [] ? TemplateSubstitutor::normalizeUnion($parts) : null;
        }

        if ($target instanceof ArrayShapeNode) {
            $values = [];
            foreach ($target->items as $item) {
                $values[] = $item->valueType;
            }

            if (! $target->sealed) {
                $values[] = $target->unsealedType !== null
                    ? $target->unsealedType->valueType
                    : (self::$mixedNode ??= new IdentifierTypeNode('mixed'));
            }

            return $values !== [] ? TemplateSubstitutor::normalizeUnion($values) : new IdentifierTypeNode('never');
        }

        if ($target instanceof GenericTypeNode) {
            $base = strtolower((string) $target->type);

            if ($base === 'list' || $base === 'non-empty-list' || $base === 'non-empty-array-list') {
                return $target->genericTypes[0] ?? (self::$mixedNode ??= new IdentifierTypeNode('mixed'));
            }

            if ($base === 'class-string-map') {
                $first = $target->genericTypes[0] ?? null;
                $second = $target->genericTypes[1] ?? null;
                if ($second === null) {
                    return self::$mixedNode ??= new IdentifierTypeNode('mixed');
                }
                if ($first instanceof TemplateDeclarationTypeNode) {
                    return TemplateSubstitutor::substitute($second, [$first->name => $first->bound]);
                }
                if ($first instanceof IdentifierTypeNode) {
                    return TemplateSubstitutor::substitute($second, [$first->name => new IdentifierTypeNode('object')]);
                }

                return $second;
            }

            if (\in_array($base, ['array', 'non-empty-array', 'iterable', 'traversable', 'generator', 'iterator'], true)) {
                $count = \count($target->genericTypes);
                if ($count >= 2) {
                    $k = $target->genericTypes[0];
                    $v = $target->genericTypes[1];
                    if ($k instanceof TemplateDeclarationTypeNode) {
                        return TemplateSubstitutor::substitute($v, [$k->name => $k->bound]);
                    }

                    return $v;
                }
                if ($count === 1) {
                    return $target->genericTypes[0];
                }

                return self::$mixedNode ??= new IdentifierTypeNode('mixed');
            }

            return null;
        }

        if ($target instanceof ArrayTypeNode) {
            return $target->type;
        }

        if ($target instanceof IdentifierTypeNode) {
            $name = $target->name;
            $lower = strtolower($name);

            if (\in_array($lower, ['array', 'non-empty-array', 'list', 'non-empty-list', 'iterable', 'traversable', 'generator', 'iterator', 'mixed'], true)) {
                return self::$mixedNode ??= new IdentifierTypeNode('mixed');
            }

            if (str_contains($name, '::')) {
                [$fqcn, $constName] = explode('::', $name, 2);

                return self::expandConstantArrayValues($fqcn, $constName);
            }

            if (ClassNameValidator::isValid($name) && enum_exists($name) && is_subclass_of($name, \BackedEnum::class)) {
                $values = [];
                foreach ($name::cases() as $case) {
                    $values[] = \is_int($case->value)
                        ? new ConstTypeNode(new ConstExprIntegerNode((string) $case->value))
                        : new ConstTypeNode(new ConstExprStringNode($case->value, ConstExprStringNode::SINGLE_QUOTED));
                }

                return $values !== [] ? TemplateSubstitutor::normalizeUnion($values) : new IdentifierTypeNode('never');
            }

            if (\defined($name)) {
                return self::expandConstantArrayValues('', $name);
            }

            return null;
        }

        if ($target instanceof ConstTypeNode && $target->constExpr instanceof ConstFetchNode) {
            return self::expandConstantArrayValues($target->constExpr->className, $target->constExpr->name);
        }

        return null;
    }

    private static function expandConstantArrayKeys(string $fqcn, string $constName): ?TypeNode
    {
        $constValue = self::resolveRawConstantValue($fqcn, $constName);
        if (! \is_array($constValue)) {
            return null;
        }

        $keys = [];
        foreach (array_keys($constValue) as $k) {
            $keys[] = \is_int($k)
                ? new ConstTypeNode(new ConstExprIntegerNode((string) $k))
                : new ConstTypeNode(new ConstExprStringNode($k, ConstExprStringNode::SINGLE_QUOTED));
        }

        return $keys !== [] ? TemplateSubstitutor::normalizeUnion($keys) : new IdentifierTypeNode('never');
    }

    private static function expandConstantArrayValues(string $fqcn, string $constName): ?TypeNode
    {
        $constValue = self::resolveRawConstantValue($fqcn, $constName);
        if (! \is_array($constValue)) {
            return null;
        }

        $values = [];
        foreach ($constValue as $v) {
            $values[] = match (true) {
                \is_string($v) => new ConstTypeNode(new ConstExprStringNode($v, ConstExprStringNode::SINGLE_QUOTED)),
                \is_int($v) => new ConstTypeNode(new ConstExprIntegerNode((string) $v)),
                \is_float($v) => new ConstTypeNode(new ConstExprFloatNode((string) $v)),
                $v === true => new ConstTypeNode(new ConstExprTrueNode()),
                $v === false => new ConstTypeNode(new ConstExprFalseNode()),
                $v === null => new ConstTypeNode(new ConstExprNullNode()),
                default => self::inferTypeFromValue($v),
            };
        }

        return $values !== [] ? TemplateSubstitutor::normalizeUnion($values) : new IdentifierTypeNode('never');
    }

    private static function resolveRawConstantValue(string $fqcn, string $constName): mixed
    {
        try {
            if ($fqcn !== '') {
                if (ClassNameValidator::isValid($fqcn) && (class_exists($fqcn) || interface_exists($fqcn) || enum_exists($fqcn))) {
                    /** @var class-string<object> $fqcn */
                    $refClass = new \ReflectionClass($fqcn);
                    if ($refClass->hasConstant($constName)) {
                        return $refClass->getConstant($constName);
                    }
                }

                return null;
            }

            return \defined($constName) ? \constant($constName) : null;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return null;
        }
    }

    private static function extractLiteralConstValue(ConstTypeNode $node, bool &$ok): mixed
    {
        $expr = $node->constExpr;
        $ok = true;

        if ($expr instanceof ConstExprStringNode) {
            return $expr->value;
        }

        if ($expr instanceof ConstExprIntegerNode) {
            return (int) $expr->value;
        }

        if ($expr instanceof ConstExprFloatNode) {
            return (float) $expr->value;
        }

        if ($expr instanceof ConstExprTrueNode) {
            return true;
        }

        if ($expr instanceof ConstExprFalseNode) {
            return false;
        }

        if ($expr instanceof ConstExprNullNode) {
            return null;
        }

        if ($expr instanceof ConstFetchNode) {
            if ($expr->className !== '' && strtolower($expr->name) === 'class') {
                return ltrim($expr->className, '\\');
            }

            $constVal = self::resolveRawConstantValue($expr->className, $expr->name);
            if ($constVal !== null) {
                return $constVal;
            }
        }

        $ok = false;

        return null;
    }

    /**
     * Recursively checks if an existing type node satisfies an expected type node under a given variance modifier.
     */
    public static function checkVariance(TypeNode $existing, TypeNode $expected, string $variance): bool
    {
        if ($existing instanceof InvalidGenericAliasBoundTypeNode || $expected instanceof InvalidGenericAliasBoundTypeNode) {
            return false;
        }

        if ($existing instanceof BoundedAliasTypeNode) {
            $existing = $existing->inner;
        }

        if ($expected instanceof BoundedAliasTypeNode) {
            $expected = $expected->inner;
        }

        if ($existing === $expected || $variance === GenericTypeNode::VARIANCE_BIVARIANT) {
            return true;
        }

        if (self::isArrayKeyEquivalent($existing) && self::isArrayKeyEquivalent($expected)) {
            return true;
        }

        if ($existing instanceof IdentifierTypeNode && $expected instanceof IdentifierTypeNode) {
            $existingName = $existing->name;
            $expectedName = $expected->name;

            if ($existingName === $expectedName || $expectedName === 'mixed' || $expectedName === '*') {
                return true;
            }

            $lowerExpected = strtolower($expectedName);
            $lowerExisting = strtolower($existingName);

            if ($lowerExpected === 'mixed' || $lowerExpected === '*') {
                return true;
            }

            if ($variance === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
                if ($lowerExisting === 'mixed' || $lowerExisting === '*') {
                    return true;
                }

                if ($lowerExisting === 'object' && ClassNameValidator::isValid($expectedName) && self::isRealTypeSymbol($expectedName)) {
                    return true;
                }

                if (isset(self::SCALAR_SUBTYPES[$lowerExisting][$lowerExpected]) || self::isScalarSubtype($lowerExpected, $lowerExisting)) {
                    return true;
                }

                if (isset(self::COLLECTION_SUBTYPES[$lowerExisting])) {
                    return isset(self::COLLECTION_SUBTYPES[$lowerExisting][$lowerExpected]);
                }

                return self::isSubclass($expectedName, $existingName);
            }

            if ($lowerExpected === 'object' && ClassNameValidator::isValid($existingName) && self::isRealTypeSymbol($existingName)) {
                return true;
            }

            if (isset(self::SCALAR_SUBTYPES[$lowerExpected][$lowerExisting]) || self::isScalarSubtype($lowerExisting, $lowerExpected)) {
                return true;
            }

            if ($variance === GenericTypeNode::VARIANCE_COVARIANT && isset(self::COLLECTION_SUBTYPES[$lowerExpected])) {
                return isset(self::COLLECTION_SUBTYPES[$lowerExpected][$lowerExisting]);
            }

            if ($variance === GenericTypeNode::VARIANCE_COVARIANT) {
                return self::isSubclass($existingName, $expectedName);
            }

            return false;
        }

        if ($existing instanceof NullableTypeNode) {
            $inner = $existing->type;
            while ($inner instanceof NullableTypeNode) {
                $inner = $inner->type;
            }
            $nullNode = self::$nullNode ??= new IdentifierTypeNode('null');
            $existing = $inner instanceof UnionTypeNode
                ? new UnionTypeNode([...$inner->types, $nullNode])
                : new UnionTypeNode([$inner, $nullNode]);
        }

        if ($expected instanceof NullableTypeNode) {
            $inner = $expected->type;
            while ($inner instanceof NullableTypeNode) {
                $inner = $inner->type;
            }
            $nullNode = self::$nullNode ??= new IdentifierTypeNode('null');
            $expected = $inner instanceof UnionTypeNode
                ? new UnionTypeNode([...$inner->types, $nullNode])
                : new UnionTypeNode([$inner, $nullNode]);
        }

        if ($expected instanceof GenericTypeNode) {
            $baseExpected = strtolower((string) $expected->type);
            if ($baseExpected === 'key-of' || $baseExpected === 'value-of') {
                $expandedExpected = self::expandKeyOrValueOf($expected);
                if ($expandedExpected !== null) {
                    return self::checkVariance($existing, $expandedExpected, $variance);
                }
            }
            if ($baseExpected === 'new' && isset($expected->genericTypes[0])) {
                $resolvedNew = TemplateSubstitutor::resolveNewType($expected->genericTypes[0]);
                if ($resolvedNew !== null) {
                    return self::checkVariance($existing, $resolvedNew, $variance);
                }
            }
        }

        if ($existing instanceof GenericTypeNode) {
            $baseExisting = strtolower((string) $existing->type);
            if ($baseExisting === 'key-of' || $baseExisting === 'value-of') {
                $expandedExisting = self::expandKeyOrValueOf($existing);
                if ($expandedExisting !== null) {
                    return self::checkVariance($expandedExisting, $expected, $variance);
                }
            }
            if ($baseExisting === 'new' && isset($existing->genericTypes[0])) {
                $resolvedNew = TemplateSubstitutor::resolveNewType($existing->genericTypes[0]);
                if ($resolvedNew !== null) {
                    return self::checkVariance($resolvedNew, $expected, $variance);
                }
            }
        }

        if ($expected instanceof IdentifierTypeNode) {
            $lowerExpected = strtolower($expected->name);
            if ($lowerExpected === 'mixed' || $lowerExpected === '*') {
                return true;
            }
        }

        if ($existing instanceof ConstTypeNode && $expected instanceof ConstTypeNode) {
            $ok1 = false;
            $ok2 = false;
            $val1 = self::extractLiteralConstValue($existing, $ok1);
            $val2 = self::extractLiteralConstValue($expected, $ok2);
            if ($ok1 && $ok2) {
                return $val1 === $val2;
            }
        }

        if ($existing instanceof ConstTypeNode) {
            $litOk = false;
            $litVal = self::extractLiteralConstValue($existing, $litOk);
            if ($litOk && \is_string($litVal) && ClassNameValidator::isValidClassString($litVal)) {
                if ($expected instanceof IdentifierTypeNode && strtolower($expected->name) === 'class-string') {
                    return true;
                }

                if ($expected instanceof GenericTypeNode && strtolower((string) $expected->type) === 'class-string') {
                    $targetBound = $expected->genericTypes[0] ?? null;
                    if ($targetBound === null) {
                        return true;
                    }

                    return self::checkVariance(new IdentifierTypeNode(ltrim($litVal, '\\')), $targetBound, GenericTypeNode::VARIANCE_COVARIANT);
                }
            }
        }

        if ($variance === GenericTypeNode::VARIANCE_INVARIANT && $existing::class === $expected::class) {
            if ((string) $existing === (string) $expected) {
                return true;
            }
        }

        if ($variance === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
            return self::checkVariance($expected, $existing, GenericTypeNode::VARIANCE_COVARIANT);
        }

        if ($expected instanceof UnionTypeNode && $variance !== GenericTypeNode::VARIANCE_INVARIANT) {
            return self::checkExpectedUnion($existing, $expected, $variance);
        }

        if ($existing instanceof UnionTypeNode && $variance !== GenericTypeNode::VARIANCE_INVARIANT) {
            return self::checkExistingUnionCovariant($existing, $expected);
        }

        if ($expected instanceof IntersectionTypeNode && $variance !== GenericTypeNode::VARIANCE_INVARIANT) {
            return self::checkExpectedIntersection($existing, $expected, $variance);
        }

        if ($existing instanceof IntersectionTypeNode && $variance !== GenericTypeNode::VARIANCE_INVARIANT) {
            return self::checkExistingIntersection($existing, $expected, $variance);
        }

        if ($existing instanceof ArrayTypeNode && $expected instanceof ArrayTypeNode) {
            return self::checkVariance($existing->type, $expected->type, $variance);
        }

        if ($existing instanceof ArrayShapeNode && $expected instanceof ArrayShapeNode) {
            return self::checkNestedArrayShapeVariance($existing, $expected, $variance);
        }

        if ($existing instanceof GenericTypeNode && $expected instanceof GenericTypeNode) {
            if (self::checkNestedGenericVariance($existing, $expected, $variance)) {
                return true;
            }

            if ($variance === GenericTypeNode::VARIANCE_COVARIANT) {
                $baseExpected = strtolower((string) $expected->type);
                $baseExisting = strtolower((string) $existing->type);

                if (isset(self::COLLECTION_SUBTYPES[$baseExpected][$baseExisting])) {
                    $allUnconstrained = true;
                    foreach ($expected->genericTypes as $gt) {
                        if (! self::isUnspecializedType($gt)) {
                            $allUnconstrained = false;

                            break;
                        }
                    }

                    if ($allUnconstrained) {
                        return true;
                    }
                }
            }

            return false;
        }

        if ($existing instanceof IdentifierTypeNode && $expected instanceof GenericTypeNode) {
            if ($variance === GenericTypeNode::VARIANCE_COVARIANT) {
                $baseExpected = strtolower((string) $expected->type);
                $baseExisting = strtolower($existing->name);
                if (isset(self::COLLECTION_SUBTYPES[$baseExpected][$baseExisting])) {
                    $allUnconstrained = true;
                    foreach ($expected->genericTypes as $gt) {
                        if (! self::isUnspecializedType($gt)) {
                            $allUnconstrained = false;

                            break;
                        }
                    }

                    if ($allUnconstrained) {
                        return true;
                    }
                }
            }

            return self::checkIdentifierAgainstGenericVariance($existing, $expected, $variance);
        }

        if ($expected instanceof IdentifierTypeNode) {
            $lowerExpected = strtolower($expected->name);

            if ($existing instanceof ArrayTypeNode || $existing instanceof ArrayShapeNode) {
                if ($variance === GenericTypeNode::VARIANCE_COVARIANT && ($lowerExpected === 'array' || $lowerExpected === 'iterable')) {
                    return true;
                }

                return false;
            }

            if ($existing instanceof GenericTypeNode) {
                $baseExisting = strtolower((string) $existing->type);

                if ($variance === GenericTypeNode::VARIANCE_COVARIANT && isset(self::COLLECTION_SUBTYPES[$lowerExpected][$baseExisting])) {
                    return true;
                }

                if (($baseExisting === 'int' || $baseExisting === 'integer') && isset(self::INT_SUPERTYPES[$lowerExpected])) {
                    return true;
                }

                if (($baseExisting === 'float' || $baseExisting === 'double') && isset(self::FLOAT_SUPERTYPES[$lowerExpected])) {
                    return true;
                }

                if ($baseExisting === 'class-string' && isset(self::STRING_SUPERTYPES[$lowerExpected])) {
                    return true;
                }

                if ($variance === GenericTypeNode::VARIANCE_COVARIANT) {
                    if ($lowerExpected === 'object' && ClassNameValidator::isValid((string) $existing->type) && self::isRealTypeSymbol((string) $existing->type)) {
                        return true;
                    }

                    return self::isSubclass((string) $existing->type, $expected->name);
                }

                return false;
            }
        }

        if (($existing instanceof ArrayTypeNode || $existing instanceof ArrayShapeNode) && $expected instanceof GenericTypeNode && $variance === GenericTypeNode::VARIANCE_COVARIANT) {
            $baseExpected = strtolower((string) $expected->type);
            if ($baseExpected === 'array' || $baseExpected === 'iterable') {
                $allUnconstrained = true;
                foreach ($expected->genericTypes as $gt) {
                    if (! self::isUnspecializedType($gt)) {
                        $allUnconstrained = false;

                        break;
                    }
                }

                if ($allUnconstrained) {
                    return true;
                }
            }
        }

        if ($expected instanceof UnionTypeNode) {
            if (self::$forceInvariantBinding) {
                return $existing instanceof UnionTypeNode
                    && self::checkUnionSetEquality($existing, $expected);
            }

            return self::checkExpectedUnion($existing, $expected, $variance);
        }

        if ($existing instanceof UnionTypeNode) {
            return false;
        }

        if ($existing instanceof IntersectionTypeNode && $expected instanceof IntersectionTypeNode) {
            return self::checkInvariantIntersectionEquality($existing, $expected);
        }

        if ($existing instanceof IntersectionTypeNode) {
            return $expected instanceof IdentifierTypeNode && strtolower($expected->name) === 'object';
        }

        if ($expected instanceof IntersectionTypeNode) {
            return false;
        }

        $existingStr = (string) $existing;
        $expectedStr = (string) $expected;

        if ($existingStr === $expectedStr || $expectedStr === 'mixed' || $expectedStr === '*') {
            return true;
        }

        $lowerExpected = strtolower($expectedStr);
        $lowerExisting = strtolower($existingStr);

        if ($lowerExpected === 'object' && ClassNameValidator::isValid($existingStr) && self::isRealTypeSymbol($existingStr)) {
            return true;
        }

        if (self::isScalarSubtype($lowerExisting, $lowerExpected)) {
            return true;
        }

        if ($variance === GenericTypeNode::VARIANCE_COVARIANT) {
            return self::isSubclass($existingStr, $expectedStr);
        }

        return false;
    }

    private static function matchesBoundOrDefault(TypeNode $existing, TypeNode $target): bool
    {
        if ($existing === $target) {
            return true;
        }

        if ($existing instanceof IdentifierTypeNode && $target instanceof IdentifierTypeNode) {
            return $existing->name === $target->name;
        }

        if (
            ($existing instanceof IdentifierTypeNode && $target instanceof UnionTypeNode)
            || ($existing instanceof UnionTypeNode && $target instanceof IdentifierTypeNode)
        ) {
            return false;
        }

        $existingStr = trim((string) $existing, '() ');
        $targetStr = trim((string) $target, '() ');

        if ($existingStr === $targetStr) {
            return true;
        }

        if (
            ! str_contains($existingStr, ' ')
            && ! str_contains($targetStr, ' ')
            && ! str_contains($existingStr, "\t")
            && ! str_contains($targetStr, "\t")
        ) {
            return false;
        }

        $normExisting = preg_replace('/\s*([|&()])\s*/', '$1', $existingStr);
        $normTarget = preg_replace('/\s*([|&()])\s*/', '$1', $targetStr);

        return $normExisting === $normTarget;
    }

    /**
     * Verifies whether a concrete class identifier satisfies an expected generic type (e.g. F-bound Rogue <: Comparable<Rogue>).
     */
    private static function checkIdentifierAgainstGenericVariance(
        IdentifierTypeNode $existing,
        GenericTypeNode $expected,
        string $variance,
    ): bool {
        if (! self::isSubclass($existing->name, (string) $expected->type)) {
            return false;
        }

        if ($variance === GenericTypeNode::VARIANCE_CONTRAVARIANT) {
            return false;
        }

        $cycleKey = $existing->name . '@' . (string) $expected;
        if (isset(self::$varianceCycleStack[$cycleKey])) {
            return true;
        }
        self::$varianceCycleStack[$cycleKey] = true;

        try {
            $classBindings = self::getClassInheritedBindings($existing->name);

            if ($variance === GenericTypeNode::VARIANCE_INVARIANT) {
                if ($classBindings === [] || self::getDeclaredClassTemplateNames($existing->name) !== []) {
                    return false;
                }
            }

            if ($classBindings !== []) {
                $parentTemplates = DocblockParser::parseClassTemplates((string) $expected->type);
                $parentTemplateNames = array_keys($parentTemplates);

                $declaredVariances = self::declaredVarianceList((string) $expected->type);

                foreach ($parentTemplateNames as $idx => $tName) {
                    if (isset($classBindings[$tName], $expected->genericTypes[$idx])) {
                        $actualArg = $classBindings[$tName];
                        $expectedArg = $expected->genericTypes[$idx];

                        if ($expectedArg instanceof IdentifierTypeNode) {
                            $isBuiltIn = SpecialTypeResolver::isBuiltInTypeKeyword($expectedArg->name);
                            $isRealType = self::isRealTypeSymbol($expectedArg->name);
                            if (! $isBuiltIn && ! $isRealType) {
                                continue;
                            }
                        }

                        $useSiteVariance = $expected->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
                        $declaredVariance = $declaredVariances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
                        $templateBound = $parentTemplates[$tName]->bound ?? null;
                        $isExpectedUpperBound = $templateBound !== null && (string) $expectedArg === (string) $templateBound;

                        $innerVariance = match (true) {
                            $useSiteVariance !== GenericTypeNode::VARIANCE_INVARIANT => $useSiteVariance,
                            $declaredVariance !== GenericTypeNode::VARIANCE_INVARIANT => $declaredVariance,
                            $isExpectedUpperBound => GenericTypeNode::VARIANCE_COVARIANT,
                            default => GenericTypeNode::VARIANCE_INVARIANT,
                        };

                        if (! self::checkVariance($actualArg, $expectedArg, $innerVariance)) {
                            return false;
                        }
                    }
                }
            }
        } finally {
            unset(self::$varianceCycleStack[$cycleKey]);
        }

        return true;
    }

    /**
     * O(1) scalar subtype verification.
     */
    private static function isScalarSubtype(string $sub, string $super): bool
    {
        if (isset(self::SCALAR_SUBTYPES[$super][$sub])) {
            return true;
        }

        if (isset(self::INT_SUPERTYPES[$super]) && (str_starts_with($sub, 'int<') || is_numeric($sub))) {
            return true;
        }

        if (isset(self::FLOAT_SUPERTYPES[$super]) && (str_starts_with($sub, 'float<') || str_starts_with($sub, 'double<'))) {
            return true;
        }

        if (isset(self::STRING_SUPERTYPES[$super]) && (str_starts_with($sub, 'class-string<') || ($sub !== '' && ($sub[0] === "'" || $sub[0] === '"')))) {
            return true;
        }

        return false;
    }

    private static function checkUnionSetEquality(UnionTypeNode $a, UnionTypeNode $b): bool
    {
        $prevInvariant = self::$forceInvariantBinding;
        self::$forceInvariantBinding = false;

        try {
            foreach ($a->types as $memberA) {
                $matched = false;
                foreach ($b->types as $memberB) {
                    if (self::checkVariance($memberA, $memberB, GenericTypeNode::VARIANCE_INVARIANT)) {
                        $matched = true;

                        break;
                    }
                }
                if (! $matched) {
                    return false;
                }
            }

            foreach ($b->types as $memberB) {
                $matched = false;
                foreach ($a->types as $memberA) {
                    if (self::checkVariance($memberB, $memberA, GenericTypeNode::VARIANCE_INVARIANT)) {
                        $matched = true;

                        break;
                    }
                }
                if (! $matched) {
                    return false;
                }
            }

            return true;
        } finally {
            self::$forceInvariantBinding = $prevInvariant;
        }
    }

    private static function checkExpectedUnion(TypeNode $existing, UnionTypeNode $expected, string $variance): bool
    {
        if ($existing instanceof IdentifierTypeNode) {
            self::$compiledUnionMembersCache ??= new WeakMap();
            $compiled = self::$compiledUnionMembersCache[$expected] ?? null;
            if ($compiled === null) {
                $names = [];
                $hasObject = false;
                foreach ($expected->types as $uType) {
                    if ($uType instanceof IdentifierTypeNode) {
                        $lower = strtolower($uType->name);
                        $names[$uType->name] = true;
                        $names[$lower] = true;
                        if ($lower === 'object') {
                            $hasObject = true;
                        }
                    }
                }
                self::$compiledUnionMembersCache[$expected] = $compiled = [
                    'names' => $names,
                    'hasObject' => $hasObject,
                ];
            }

            if (isset($compiled['names'][$existing->name])) {
                return true;
            }

            if ($compiled['hasObject'] && ClassNameValidator::isValid($existing->name) && self::isRealTypeSymbol($existing->name)) {
                return true;
            }
        }

        if ($existing instanceof UnionTypeNode) {
            foreach ($existing->types as $existingVariant) {
                if (! self::checkExpectedUnion($existingVariant, $expected, $variance)) {
                    return false;
                }
            }

            return true;
        }

        foreach ($expected->types as $unionVariant) {
            if (self::checkVariance($existing, $unionVariant, $variance)) {
                return true;
            }
        }

        return false;
    }

    private static function checkExistingUnionCovariant(UnionTypeNode $existing, TypeNode $expected): bool
    {
        foreach ($existing->types as $existingVariant) {
            if (! self::checkVariance($existingVariant, $expected, GenericTypeNode::VARIANCE_COVARIANT)) {
                return false;
            }
        }

        return true;
    }

    private static function checkExpectedIntersection(TypeNode $existing, IntersectionTypeNode $expected, string $variance): bool
    {
        foreach ($expected->types as $intersectionMember) {
            if (! self::checkVariance($existing, $intersectionMember, $variance)) {
                return false;
            }
        }

        return true;
    }

    private static function checkExistingIntersection(IntersectionTypeNode $existing, TypeNode $expected, string $variance): bool
    {
        foreach ($existing->types as $existingMember) {
            if (self::checkVariance($existingMember, $expected, $variance)) {
                return true;
            }
        }

        return false;
    }

    private static function checkInvariantIntersectionEquality(IntersectionTypeNode $existing, IntersectionTypeNode $expected): bool
    {
        $existingMembers = self::flattenIntersectionMembers($existing);
        $expectedMembers = self::flattenIntersectionMembers($expected);

        foreach ($expectedMembers as $expectedMember) {
            $matched = false;
            foreach ($existingMembers as $existingMember) {
                if (self::checkVariance($existingMember, $expectedMember, GenericTypeNode::VARIANCE_INVARIANT)) {
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                return false;
            }
        }

        foreach ($existingMembers as $existingMember) {
            $matched = false;
            foreach ($expectedMembers as $expectedMember) {
                if (self::checkVariance($existingMember, $expectedMember, GenericTypeNode::VARIANCE_INVARIANT)) {
                    $matched = true;

                    break;
                }
            }

            if (! $matched) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<TypeNode>
     */
    private static function flattenIntersectionMembers(IntersectionTypeNode $node): array
    {
        $members = [];
        foreach ($node->types as $member) {
            if ($member instanceof IntersectionTypeNode) {
                foreach (self::flattenIntersectionMembers($member) as $nested) {
                    $members[] = $nested;
                }
            } else {
                $members[] = $member;
            }
        }

        return $members;
    }

    private static function checkNestedGenericVariance(GenericTypeNode $existing, GenericTypeNode $expected, string $variance = GenericTypeNode::VARIANCE_INVARIANT): bool
    {
        $expectedClassName = (string) $expected->type;
        $lowerExpected = strtolower($expectedClassName);

        if ($lowerExpected === 'class-string') {
            if (strtolower((string) $existing->type) !== 'class-string') {
                return false;
            }

            $exInner = $existing->genericTypes[0] ?? new IdentifierTypeNode('object');
            $expInner = $expected->genericTypes[0] ?? new IdentifierTypeNode('object');

            return self::checkVariance($exInner, $expInner, $variance);
        }

        $isCollection = isset(self::COLLECTION_SUBTYPES[$lowerExpected]);

        if ($isCollection) {
            $lowerExisting = strtolower((string) $existing->type);
            if ($variance === GenericTypeNode::VARIANCE_INVARIANT) {
                if ($lowerExisting !== $lowerExpected) {
                    return false;
                }
            } elseif (! isset(self::COLLECTION_SUBTYPES[$lowerExpected][$lowerExisting])) {
                return false;
            }

            if (
                $lowerExisting === 'class-string-map'
                || $lowerExpected === 'class-string-map'
                || (isset($existing->genericTypes[0]) && $existing->genericTypes[0] instanceof TemplateDeclarationTypeNode)
                || (isset($expected->genericTypes[0]) && $expected->genericTypes[0] instanceof TemplateDeclarationTypeNode)
            ) {
                return self::checkDependentCollectionVariance($existing, $lowerExisting, $expected, $lowerExpected, $variance);
            }

            $existingArgs = self::normalizeCollectionTypeArgs($existing->genericTypes);
            $expectedArgs = self::normalizeCollectionTypeArgs($expected->genericTypes);

            if (\count($existingArgs) === 2 && \count($expectedArgs) === 1) {
                $expectedArgs = self::expandCollectionTypeArgs($lowerExpected, $expectedArgs);
            } elseif (\count($existingArgs) === 1 && \count($expectedArgs) === 2) {
                $existingArgs = self::expandCollectionTypeArgs($lowerExisting, $existingArgs);
            }

            foreach ($expectedArgs as $idx => $expectedInner) {
                $existingInner = $existingArgs[$idx] ?? (self::$mixedNode ??= new IdentifierTypeNode('mixed'));
                if (! self::checkVariance($existingInner, $expectedInner, $variance)) {
                    return false;
                }
            }

            return true;
        }

        $existingClassName = ltrim((string) $existing->type, '\\');
        $normalizedExpectedClass = ltrim($expectedClassName, '\\');

        if ($variance === GenericTypeNode::VARIANCE_INVARIANT && ! interface_exists($normalizedExpectedClass, false)) {
            if (strcasecmp($existingClassName, $normalizedExpectedClass) !== 0) {
                return false;
            }
        } elseif (! is_a($existingClassName, $normalizedExpectedClass, true)) {
            return false;
        }

        $existingArgs = $existing->genericTypes;
        if (strcasecmp($existingClassName, $normalizedExpectedClass) !== 0) {
            $projected = self::projectGenericArgsToAncestor($existingClassName, $existingArgs, $normalizedExpectedClass);
            if ($projected !== null) {
                $existingArgs = $projected;
            }
        }

        $declaredVariances = self::declaredVarianceList($expectedClassName);

        foreach ($expected->genericTypes as $idx => $expectedInner) {
            if ($expectedInner instanceof IdentifierTypeNode) {
                $isBuiltIn = SpecialTypeResolver::isBuiltInTypeKeyword($expectedInner->name);
                $isRealType = self::isRealTypeSymbol($expectedInner->name);
                if (! $isBuiltIn && ! $isRealType) {
                    continue;
                }
            }

            $existingInner = $existingArgs[$idx] ?? new IdentifierTypeNode('mixed');
            $useSiteVariance = $expected->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
            $declaredVariance = $declaredVariances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;

            if ($variance === GenericTypeNode::VARIANCE_INVARIANT) {
                $innerVariance = $useSiteVariance === GenericTypeNode::VARIANCE_BIVARIANT
                    ? GenericTypeNode::VARIANCE_BIVARIANT
                    : GenericTypeNode::VARIANCE_INVARIANT;
            } else {
                $innerVariance = ($useSiteVariance !== GenericTypeNode::VARIANCE_INVARIANT)
                    ? $useSiteVariance
                    : ($declaredVariance !== GenericTypeNode::VARIANCE_INVARIANT ? $declaredVariance : GenericTypeNode::VARIANCE_INVARIANT);
            }

            if (! self::checkVariance($existingInner, $expectedInner, $innerVariance)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Projects generic type arguments of a subtype (e.g. HktBox<Dog>) onto an ancestor
     * class or interface (e.g. Kind<BoxWitness, Dog>) via @extends/@implements/@use.
     *
     * @param array<TypeNode> $subArgs
     *
     * @return list<TypeNode>|null
     */
    private static function projectGenericArgsToAncestor(string $subClass, array $subArgs, string $targetAncestor): ?array
    {
        $subClass = ltrim($subClass, '\\');
        $targetAncestor = ltrim($targetAncestor, '\\');

        if (! isset(self::$genericProjectionCache[$subClass]) || ! \array_key_exists($targetAncestor, self::$genericProjectionCache[$subClass])) {
            self::$genericProjectionCache[$subClass][$targetAncestor] = self::computeGenericProjection($subClass, $targetAncestor) ?? false;
        }

        $projectionPattern = self::$genericProjectionCache[$subClass][$targetAncestor];
        if ($projectionPattern === false) {
            return null;
        }

        $subDeclaredNames = self::getDeclaredClassTemplateNames($subClass);
        [$subHierarchyTemplates] = self::hierarchyTemplatesForClass($subClass);
        $subTemplateList = $subDeclaredNames !== []
            ? array_values(array_intersect_key($subHierarchyTemplates, array_fill_keys($subDeclaredNames, true)))
            : array_values($subHierarchyTemplates);

        $normalizedSubArgs = self::normalizeGenericArguments($subArgs, $subTemplateList);
        /** @var array<string, TypeNode> $subBindings */
        $subBindings = [];
        foreach ($subTemplateList as $idx => $tTag) {
            if (isset($normalizedSubArgs[$idx])) {
                $subBindings[$tTag->name] = $normalizedSubArgs[$idx];
            }
        }

        $projected = [];
        foreach ($projectionPattern as $patternArg) {
            $projected[] = $subBindings !== []
                ? TemplateSubstitutor::substitute($patternArg, $subBindings)
                : $patternArg;
        }

        return $projected;
    }

    /**
     * Walks @extends/@implements/@use upward from $subClass to $targetAncestor, returning
     * the target's positional generic arguments expressed in $subClass's own template names.
     *
     * @return list<TypeNode>|null
     */
    private static function computeGenericProjection(string $subClass, string $targetAncestor): ?array
    {
        if (! ClassNameValidator::isValid($subClass) || ! ClassNameValidator::isValid($targetAncestor)) {
            return null;
        }

        if (! self::isRealTypeSymbol($subClass) || ! self::isRealTypeSymbol($targetAncestor)) {
            return null;
        }

        try {
            /** @var class-string<object> $subClass */
            /** @var list<array{0: class-string<object>, 1: array<string, TypeNode>}> $queue */
            $queue = [[$subClass, []]];
            /** @var array<string, true> $visited */
            $visited = [strtolower($subClass) => true];
            $qIdx = 0;

            while (isset($queue[$qIdx])) {
                [$currClass, $currBindings] = $queue[$qIdx++];
                $refClass = self::$refClassCache[$currClass] ??= new \ReflectionClass($currClass);
                $currAliases = DocblockParser::parseClassAliases($currClass);
                $currDeclaredNames = self::getDeclaredClassTemplateNames($currClass);
                /** @var array<string, true> $currIgnoredTemplates */
                $currIgnoredTemplates = $currDeclaredNames !== [] ? array_fill_keys($currDeclaredNames, true) : [];
                $docs = self::collectDocsForClassHierarchyMember($refClass);

                foreach ($docs as $rawDoc) {
                    $phpDocNode = DocblockExtractor::parseDocString($rawDoc);

                    foreach (DocblockExtractor::getInheritedTags($phpDocNode) as $inheritedTag) {
                        $genericNode = $inheritedTag->type;
                        if (! ($genericNode instanceof GenericTypeNode)) {
                            continue;
                        }

                        $parentFqcn = ltrim(SpecialTypeResolver::resolveFqcn((string) $genericNode->type, $refClass), '\\');
                        if (! ClassNameValidator::isValid($parentFqcn) || ! self::isRealTypeSymbol($parentFqcn)) {
                            continue;
                        }

                        if (strcasecmp($parentFqcn, $targetAncestor) !== 0 && ! is_a($parentFqcn, $targetAncestor, true) && ! trait_exists($parentFqcn)) {
                            continue;
                        }

                        $parentDeclaredNames = self::getDeclaredClassTemplateNames($parentFqcn);
                        [$parentHierarchyTemplates] = self::hierarchyTemplatesForClass($parentFqcn);
                        $parentTemplateList = $parentDeclaredNames !== []
                            ? array_values(array_intersect_key($parentHierarchyTemplates, array_fill_keys($parentDeclaredNames, true)))
                            : array_values($parentHierarchyTemplates);

                        $resolvedArgs = [];
                        foreach ($genericNode->genericTypes as $gt) {
                            $arg = $currAliases !== [] ? DocblockParser::substituteAliases($gt, $currAliases) : $gt;
                            $arg = SpecialTypeResolver::resolve($arg, $refClass, null, $currIgnoredTemplates);
                            if ($currBindings !== []) {
                                $arg = TemplateSubstitutor::substitute($arg, $currBindings);
                            }
                            $resolvedArgs[] = $arg;
                        }

                        $normalizedArgs = array_values(self::normalizeGenericArguments($resolvedArgs, $parentTemplateList));

                        if (strcasecmp($parentFqcn, $targetAncestor) === 0) {
                            return $normalizedArgs;
                        }

                        $lowerParent = strtolower($parentFqcn);
                        if (! isset($visited[$lowerParent])) {
                            $visited[$lowerParent] = true;
                            /** @var array<string, TypeNode> $nextBindings */
                            $nextBindings = [];
                            foreach ($parentTemplateList as $idx => $pTag) {
                                if (isset($normalizedArgs[$idx])) {
                                    $nextBindings[$pTag->name] = $normalizedArgs[$idx];
                                }
                            }
                            /** @var class-string<object> $parentFqcn */
                            $queue[] = [$parentFqcn, $nextBindings];
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return null;
    }

    private static function checkDependentCollectionVariance(
        GenericTypeNode $existing,
        string $lowerExisting,
        GenericTypeNode $expected,
        string $lowerExpected,
        string $variance
    ): bool {
        $existingIsCsm = $lowerExisting === 'class-string-map';
        $expectedIsCsm = $lowerExpected === 'class-string-map';
        $existingIsDep = $existingIsCsm || (isset($existing->genericTypes[0]) && $existing->genericTypes[0] instanceof TemplateDeclarationTypeNode);
        $expectedIsDep = $expectedIsCsm || (isset($expected->genericTypes[0]) && $expected->genericTypes[0] instanceof TemplateDeclarationTypeNode);

        // Both are class-string-map: compare bounds & alpha-renamed value types
        if ($existingIsCsm && $expectedIsCsm) {
            [$exName, $exBound, $exVal] = self::extractClassStringMapParts($existing);
            [$expName, $expBound, $expVal] = self::extractClassStringMapParts($expected);

            if (! self::checkVariance($exBound, $expBound, $variance)) {
                return false;
            }

            if ($exName !== null && $expName !== null && $exName !== $expName) {
                $exVal = TemplateSubstitutor::substitute($exVal, [$exName => new IdentifierTypeNode($expName)]);
            }

            return self::checkVariance($exVal, $expVal, $variance);
        }

        // Both declare key templates via TemplateDeclarationTypeNode (non-csm)
        if ($existingIsDep && $expectedIsDep && ! $existingIsCsm && ! $expectedIsCsm) {
            if ($variance === GenericTypeNode::VARIANCE_INVARIANT && $lowerExisting !== $lowerExpected) {
                return false;
            }

            /** @var TemplateDeclarationTypeNode $exKey */
            $exKey = $existing->genericTypes[0];
            /** @var TemplateDeclarationTypeNode $expKey */
            $expKey = $expected->genericTypes[0];

            if (! self::checkVariance($exKey->bound, $expKey->bound, $variance)) {
                return false;
            }

            $exVal = $existing->genericTypes[1] ?? (self::$mixedNode ??= new IdentifierTypeNode('mixed'));
            $expVal = $expected->genericTypes[1] ?? (self::$mixedNode ??= new IdentifierTypeNode('mixed'));

            if ($exKey->name !== $expKey->name) {
                $exVal = TemplateSubstitutor::substitute($exVal, [$exKey->name => new IdentifierTypeNode($expKey->name)]);
            }

            return self::checkVariance($exVal, $expVal, $variance);
        }

        // Dependent existing vs non-dependent expected collection (covariant widening only)
        if ($existingIsDep && ! $expectedIsDep && $variance === GenericTypeNode::VARIANCE_COVARIANT) {
            if ($existingIsCsm) {
                [$exName, $exBound, $exVal] = self::extractClassStringMapParts($existing);
                $widenedKey = new GenericTypeNode(new IdentifierTypeNode('class-string'), [$exBound]);
                $widenedVal = $exName !== null
                    ? TemplateSubstitutor::substitute($exVal, [$exName => $exBound])
                    : $exVal;
            } else {
                /** @var TemplateDeclarationTypeNode $exKey */
                $exKey = $existing->genericTypes[0];
                $exVal = $existing->genericTypes[1] ?? (self::$mixedNode ??= new IdentifierTypeNode('mixed'));
                $widenedKey = $exKey->bound;
                $widenedVal = TemplateSubstitutor::substitute($exVal, [$exKey->name => $exKey->bound]);
            }

            $expectedArgs = self::normalizeCollectionTypeArgs($expected->genericTypes);
            if (\count($expectedArgs) === 1) {
                $expectedArgs = self::expandCollectionTypeArgs($lowerExpected, $expectedArgs);
            }

            return self::checkVariance($widenedKey, $expectedArgs[0], GenericTypeNode::VARIANCE_COVARIANT)
                && self::checkVariance($widenedVal, $expectedArgs[1], GenericTypeNode::VARIANCE_COVARIANT);
        }

        return false;
    }

    /**
     * @return array{0: ?string, 1: TypeNode, 2: TypeNode}
     */
    private static function extractClassStringMapParts(GenericTypeNode $node): array
    {
        $first = $node->genericTypes[0] ?? null;
        $val = $node->genericTypes[1] ?? (self::$mixedNode ??= new IdentifierTypeNode('mixed'));

        if ($first instanceof TemplateDeclarationTypeNode) {
            return [$first->name, $first->bound, $val];
        }

        if ($first instanceof IdentifierTypeNode) {
            return [$first->name, new IdentifierTypeNode('object'), $val];
        }

        return [null, new IdentifierTypeNode('object'), $val];
    }

    /**
     * @param array<TypeNode> $args
     *
     * @return list<TypeNode>
     */
    private static function normalizeCollectionTypeArgs(array $args): array
    {
        $args = array_values($args);
        if ($args === []) {
            return [self::$mixedNode ??= new IdentifierTypeNode('mixed')];
        }

        if (\count($args) >= 2) {
            return [$args[0], $args[1]];
        }

        return [$args[0]];
    }

    /**
     * Expands a 1-arg collection generic [V] into [K, V] using its implicit key type.
     *
     * @param list<TypeNode> $args
     *
     * @return array{0: TypeNode, 1: TypeNode}
     */
    private static function expandCollectionTypeArgs(string $lowerBase, array $args): array
    {
        $keyNode = ($lowerBase === 'list' || $lowerBase === 'non-empty-list')
            ? (self::$intNode ??= new IdentifierTypeNode('int'))
            : new IdentifierTypeNode('array-key');

        return [$keyNode, $args[0]];
    }

    private static function isArrayKeyEquivalent(TypeNode $node): bool
    {
        if ($node instanceof IdentifierTypeNode) {
            return strtolower($node->name) === 'array-key';
        }

        if ($node instanceof UnionTypeNode && \count($node->types) === 2) {
            $hasInt = false;
            $hasString = false;

            foreach ($node->types as $member) {
                if (! ($member instanceof IdentifierTypeNode)) {
                    return false;
                }

                $lower = strtolower($member->name);
                if ($lower === 'int' || $lower === 'integer') {
                    $hasInt = true;
                } elseif ($lower === 'string') {
                    $hasString = true;
                } else {
                    return false;
                }
            }

            return $hasInt && $hasString;
        }

        return false;
    }

    private static function isSpecializedCollectionType(TypeNode $node): bool
    {
        if ($node instanceof ArrayTypeNode || $node instanceof ArrayShapeNode) {
            return true;
        }

        if ($node instanceof GenericTypeNode) {
            return isset(self::COLLECTION_SUBTYPES[strtolower((string) $node->type)]);
        }

        return false;
    }

    /**
     * Lazily verifies an instance's runtime array properties when a shallow 'list'/'array'
     * binding is checked against a specialized collection type (e.g. list<bool>, array<int|string, string>).
     *
     * @param array<string, TypeNode> $existingBindings
     */
    private static function verifyShallowCollectionRefinement(
        object $instance,
        string $templateName,
        string $existingShallowName,
        TypeNode $expectedTypeNode,
        array $existingBindings,
        bool $isReturnContext = false
    ): bool {
        if ($existingShallowName === 'array') {
            if ($expectedTypeNode instanceof ArrayShapeNode && $expectedTypeNode->kind === ArrayShapeNode::KIND_LIST) {
                return false;
            }
            $expectedBase = $expectedTypeNode instanceof GenericTypeNode
                ? strtolower((string) $expectedTypeNode->type)
                : '';

            if ($expectedBase === 'list' || $expectedBase === 'non-empty-list') {
                return false;
            }
        }

        $expectedKey = (string) $expectedTypeNode;
        $cacheExpectedKey = ($isReturnContext ? 'ret:' : '') . $expectedKey;
        self::$verifiedShallowRefinements ??= new WeakMap();
        $cached = self::$verifiedShallowRefinements[$instance][$templateName][$cacheExpectedKey] ?? null;
        if ($cached !== null) {
            return $cached;
        }

        $actualClass = $instance::class;
        if (! isset(self::$templatePropertyPlanCache[$actualClass][$templateName])) {
            $plan = [];

            try {
                $ref = new \ReflectionClass($actualClass);
                $needle = [$templateName => true];

                foreach ($ref->getProperties() as $prop) {
                    if ($prop->isStatic()) {
                        continue;
                    }

                    $propType = DocblockParser::parseProperty($actualClass, $prop->getName());
                    if ($propType !== null && DocblockParser::typeReferencesTemplate($propType, $needle)) {
                        $plan[] = ['prop' => $prop, 'type' => $propType];
                    }
                }
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
            }

            self::$templatePropertyPlanCache[$actualClass][$templateName] = $plan;
        }

        $propPlan = self::$templatePropertyPlanCache[$actualClass][$templateName];
        if ($propPlan === []) {
            return false;
        }

        [$classTemplates] = self::hierarchyTemplatesForClass($actualClass);
        $testBindings = $existingBindings;
        $testBindings[$templateName] = $expectedTypeNode;
        $registry = \TypePHP\Internal\RuntimeTypeChecker::getRegistry();
        $checkedAny = false;

        foreach ($propPlan as $entry) {
            $prop = $entry['prop'];

            try {
                if (\PHP_VERSION_ID >= 80400 && $prop->isVirtual()) {
                    if (! $prop->hasHook(\PropertyHookType::Get)) {
                        continue;
                    }

                    $val = $prop->getValue($instance);
                } else {
                    if ((\PHP_VERSION_ID >= 80400 && $prop->isLazy($instance)) || ! $prop->isInitialized($instance)) {
                        continue;
                    }

                    $val = $prop->getValue($instance);
                }
            } catch (\Throwable) {
                /** @var array<string, array<string, bool>> $instMap */
                $instMap = self::$verifiedShallowRefinements[$instance] ?? [];
                $instMap[$templateName][$cacheExpectedKey] = false;
                self::$verifiedShallowRefinements[$instance] = $instMap;

                return false;
            }

            $checkedAny = true;
            $substitutedType = TemplateSubstitutor::substitute($entry['type'], $testBindings, $classTemplates);
            $err = $registry->validate($val, $substitutedType, $isReturnContext ? 'Return value' : '');

            if ($err !== null) {
                /** @var array<string, array<string, bool>> $instMap */
                $instMap = self::$verifiedShallowRefinements[$instance] ?? [];
                $instMap[$templateName][$cacheExpectedKey] = false;
                self::$verifiedShallowRefinements[$instance] = $instMap;

                return false;
            }
        }

        if (! $checkedAny) {
            return false;
        }

        /** @var array<string, array<string, bool>> $instMap */
        $instMap = self::$verifiedShallowRefinements[$instance] ?? [];
        $instMap[$templateName][$cacheExpectedKey] = true;
        self::$verifiedShallowRefinements[$instance] = $instMap;

        return true;
    }

    private static function isSubclass(string $sub, string $super): bool
    {
        if (isset(self::$subclassCache[$sub][$super])) {
            return self::$subclassCache[$sub][$super];
        }

        $baseSub = ($pos = strpos($sub, '<')) !== false ? substr($sub, 0, $pos) : $sub;
        $baseSuper = ($pos = strpos($super, '<')) !== false ? substr($super, 0, $pos) : $super;

        $baseSub = ltrim(trim($baseSub), '\\');
        $baseSuper = ltrim(trim($baseSuper), '\\');

        $result = false;

        if (
            ClassNameValidator::isValid($baseSub)
            && ClassNameValidator::isValid($baseSuper)
            && self::isRealTypeSymbol($baseSub)
            && self::isRealTypeSymbol($baseSuper)
        ) {
            $result = is_a($baseSub, $baseSuper, true);
        }

        return self::$subclassCache[$sub][$super] = $result;
    }

    /**
     * Parses a type string and binds generic templates to an object instance.
     */
    public static function bindInstance(object $instance, string $typeString, string $file = ''): object
    {
        $cached = self::$parsedBindInstanceTypeCache[$file][$typeString] ?? null;

        if ($cached === null) {
            try {
                [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
                $tokens = new TokenIterator($lexer->tokenize($typeString));
                $typeNode = $typeParser->parse($tokens);

                if ($file !== '') {
                    $typeNode = SpecialTypeResolver::resolveForFile($typeNode, $file);
                }

                while ($typeNode instanceof NullableTypeNode) {
                    $typeNode = $typeNode->type;
                }

                $cached = self::$parsedBindInstanceTypeCache[$file][$typeString] = $typeNode;
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore
                self::$parsedBindInstanceTypeCache[$file][$typeString] = false;

                return $instance;
            }
        }

        if ($cached === false) {
            return $instance;
        }

        try {
            if ($cached instanceof GenericTypeNode) {
                self::bindInstanceFromNode($instance, $cached, '', false, false, true);
            } elseif ($cached instanceof UnionTypeNode || $cached instanceof IntersectionTypeNode) {
                $matching = self::collectMatchingObjectGenericNodes($instance, $cached);
                if (\count($matching) === 1) {
                    self::bindInstanceFromNode($instance, $matching[0], '', false, false, true);
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return $instance;
    }

    /**
     * Infers a TypeNode AST representation from a raw PHP value using cached singleton nodes.
     */
    public static function inferTypeFromValue(mixed $value): TypeNode
    {
        if (\is_int($value)) {
            return self::$intNode ??= new IdentifierTypeNode('int');
        }
        if (\is_string($value)) {
            return self::$stringNode ??= new IdentifierTypeNode('string');
        }
        if (\is_float($value)) {
            return self::$floatNode ??= new IdentifierTypeNode('float');
        }
        if (\is_bool($value)) {
            return self::$boolNode ??= new IdentifierTypeNode('bool');
        }
        if (\is_array($value)) {
            return array_is_list($value)
                ? (self::$listNode ??= new IdentifierTypeNode('list'))
                : (self::$arrayNode ??= new IdentifierTypeNode('array'));
        }

        if (\is_object($value)) {
            $className = $value::class;
            $declaredTemplateNames = self::getDeclaredClassTemplateNames($className);

            if ($declaredTemplateNames !== [] && self::$instanceTemplateBindings !== null && isset(self::$instanceTemplateBindings[$value])) {
                $instanceBindings = self::$instanceTemplateBindings[$value];
                $genericTypes = [];

                foreach ($declaredTemplateNames as $tName) {
                    if (isset($instanceBindings[$tName])) {
                        $genericTypes[] = $instanceBindings[$tName];
                    }
                }

                if ($genericTypes !== []) {
                    return new GenericTypeNode(self::$classNodeCache[$className] ??= new IdentifierTypeNode($className), $genericTypes);
                }
            }

            return self::$classNodeCache[$className] ??= new IdentifierTypeNode($className);
        }

        if ($value === null) {
            return self::$nullNode ??= new IdentifierTypeNode('null');
        }

        return self::$mixedNode ??= new IdentifierTypeNode('mixed');
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function extractSingleGenericTypeString(string $typeString): ?array
    {
        if (isset(self::$singleGenericExtractCache[$typeString])) {
            $cached = self::$singleGenericExtractCache[$typeString];

            return $cached !== false ? $cached : null;
        }

        try {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $tokens = new TokenIterator($lexer->tokenize($typeString));
            $typeNode = $typeParser->parse($tokens);

            $candidates = self::collectObjectGenericNodesFromType($typeNode);
            if (\count($candidates) === 1) {
                $node = $candidates[0];

                return self::$singleGenericExtractCache[$typeString] = [(string) $node, (string) $node->type];
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        self::$singleGenericExtractCache[$typeString] = false;

        return null;
    }

    /**
     * @return list<GenericTypeNode>
     */
    private static function collectObjectGenericNodesFromType(TypeNode $node): array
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
                foreach (self::collectObjectGenericNodesFromType($member) as $found) {
                    $collected[] = $found;
                }
            }

            return $collected;
        }

        return [];
    }

    /**
     * @return list<GenericTypeNode>
     */
    private static function collectMatchingObjectGenericNodes(object $instance, TypeNode $node): array
    {
        $matching = [];
        foreach (self::collectObjectGenericNodesFromType($node) as $candidate) {
            $baseName = (string) $candidate->type;
            if (is_a($instance, $baseName)) {
                $matching[] = $candidate;
            }
        }

        return $matching;
    }

    /**
     * @return array<string, TypeNode>|null
     */
    public static function getTopCallFrame(string $function): ?array
    {
        return self::$topCallFrame[$function] ?? null;
    }

    private static function ensureInstanceInherited(object $instance): void
    {
        if (self::$instanceTemplateBindings === null || ! isset(self::$instanceTemplateBindings[$instance])) {
            if (self::$pendingCloneSource !== null && is_a($instance, self::$pendingCloneSource::class)) {
                self::copyInstanceBindings(self::$pendingCloneSource, $instance);
            } elseif (
                ! isset(self::$noInheritedBindingsClasses[$instance::class])
                && (self::$inheritedResolvedForInstance === null || ! isset(self::$inheritedResolvedForInstance[$instance]))
            ) {
                self::resolveInheritedTemplates($instance, $instance::class);
            }
        }
    }

    /**
     * Checks if a symbol represents an existing class, interface, enum, or trait with fast non-autoloading cache.
     */
    private static function isRealTypeSymbol(string $name): bool
    {
        if (isset(self::$realTypeSymbolCache[$name])) {
            return self::$realTypeSymbolCache[$name];
        }

        if (
            class_exists($name, false)
            || interface_exists($name, false)
            || enum_exists($name, false)
            || trait_exists($name, false)
        ) {
            return self::$realTypeSymbolCache[$name] = true;
        }

        if (class_exists($name, true)) {
            return self::$realTypeSymbolCache[$name] = true;
        }

        return self::$realTypeSymbolCache[$name] = self::nonClassSymbolExistsNoAutoload($name);
    }

    private static function nonClassSymbolExistsNoAutoload(string $name): bool
    {
        return interface_exists($name, false)
            || enum_exists($name, false)
            || trait_exists($name, false);
    }

    /**
     * Resolves FQCNs inside an inherited generic TypeNode AST.
     *
     * @param \ReflectionClass<object> $ref
     */
    private static function resolveTypeNodeAst(TypeNode $n, \ReflectionClass $ref): TypeNode
    {
        if ($n instanceof BoundedAliasTypeNode) {
            $resolvedInner = self::resolveTypeNodeAst($n->inner, $ref);
            $resolvedConstraints = [];
            foreach ($n->constraints as $constraint) {
                $resolvedConstraints[] = [
                    'alias' => $constraint['alias'],
                    'template' => $constraint['template'],
                    'arg' => self::resolveTypeNodeAst($constraint['arg'], $ref),
                    'bound' => self::resolveTypeNodeAst($constraint['bound'], $ref),
                ];
            }

            return (new BoundedAliasTypeNode($resolvedInner, $resolvedConstraints))->evaluateConstraints();
        }

        if ($n instanceof IdentifierTypeNode) {
            $lower = strtolower($n->name);
            if ($lower === 'self' || $lower === 'static' || $lower === '$this') {
                return new IdentifierTypeNode($ref->getName());
            }

            if ($lower === 'parent') {
                $parent = $ref->getParentClass();

                return new IdentifierTypeNode($parent !== false ? $parent->getName() : 'parent');
            }

            if (str_contains($n->name, '::')) {
                [$className, $memberName] = explode('::', $n->name, 2);
                $lowerClass = strtolower($className);
                if ($lowerClass === 'self' || $lowerClass === 'static' || $lowerClass === '$this') {
                    $resolvedClass = $ref->getName();
                } elseif ($lowerClass === 'parent') {
                    $parent = $ref->getParentClass();
                    $resolvedClass = $parent !== false ? $parent->getName() : 'parent';
                } else {
                    $resolvedClass = SpecialTypeResolver::resolveFqcn($className, $ref);
                }

                return new IdentifierTypeNode($resolvedClass . '::' . $memberName);
            }

            return new IdentifierTypeNode(SpecialTypeResolver::resolveFqcn($n->name, $ref));
        }

        if ($n instanceof ThisTypeNode) {
            return new IdentifierTypeNode($ref->getName());
        }

        if ($n instanceof ConstTypeNode) {
            if ($n->constExpr instanceof ConstFetchNode && $n->constExpr->className !== '') {
                $className = $n->constExpr->className;
                $lowerClassName = strtolower($className);

                if ($lowerClassName === 'self' || $lowerClassName === 'static' || $lowerClassName === '$this') {
                    $resolvedClass = $ref->getName();
                } elseif ($lowerClassName === 'parent') {
                    $parent = $ref->getParentClass();
                    $resolvedClass = $parent !== false ? $parent->getName() : 'parent';
                } else {
                    $resolvedClass = SpecialTypeResolver::resolveFqcn($className, $ref);
                }

                return new ConstTypeNode(new ConstFetchNode($resolvedClass, $n->constExpr->name));
            }

            return $n;
        }

        if ($n instanceof GenericTypeNode) {
            $lower = strtolower((string) $n->type);
            $baseName = match ($lower) {
                'self', 'static', '$this' => $ref->getName(),
                'parent' => ($parent = $ref->getParentClass()) !== false ? $parent->getName() : 'parent',
                default => SpecialTypeResolver::resolveFqcn((string) $n->type, $ref),
            };

            $base = new IdentifierTypeNode($baseName);
            $generics = [];
            foreach ($n->genericTypes as $gt) {
                $generics[] = self::resolveTypeNodeAst($gt, $ref);
            }

            return new GenericTypeNode($base, $generics, $n->variances);
        }

        if ($n instanceof ArrayTypeNode) {
            return new ArrayTypeNode(self::resolveTypeNodeAst($n->type, $ref));
        }

        if ($n instanceof NullableTypeNode) {
            return new NullableTypeNode(self::resolveTypeNodeAst($n->type, $ref));
        }

        if ($n instanceof UnionTypeNode) {
            $types = [];
            foreach ($n->types as $t) {
                $types[] = self::resolveTypeNodeAst($t, $ref);
            }

            return new UnionTypeNode($types);
        }

        if ($n instanceof IntersectionTypeNode) {
            $types = [];
            foreach ($n->types as $t) {
                $types[] = self::resolveTypeNodeAst($t, $ref);
            }

            return new IntersectionTypeNode($types);
        }

        if ($n instanceof ArrayShapeNode) {
            $items = [];
            foreach ($n->items as $item) {
                $keyName = $item->keyName;

                if ($keyName instanceof ConstFetchNode && $keyName->className !== '') {
                    $className = $keyName->className;
                    $constName = $keyName->name;
                    $lowerClassName = strtolower($className);

                    if ($lowerClassName === 'self' || $lowerClassName === 'static' || $lowerClassName === '$this') {
                        $resolvedClass = $ref->getName();
                    } elseif ($lowerClassName === 'parent') {
                        $parent = $ref->getParentClass();
                        $resolvedClass = $parent !== false ? $parent->getName() : 'parent';
                    } else {
                        $resolvedClass = SpecialTypeResolver::resolveFqcn($className, $ref);
                    }

                    $resolvedKeyNode = SpecialTypeResolver::resolveConstantKeyValue($resolvedClass, $constName);
                    $keyName = $resolvedKeyNode ?? new ConstFetchNode($resolvedClass, $constName);
                } elseif ($keyName instanceof IdentifierTypeNode && str_contains($keyName->name, '::')) {
                    [$className, $constName] = explode('::', $keyName->name, 2);
                    $lowerClassName = strtolower($className);

                    if ($lowerClassName === 'self' || $lowerClassName === 'static' || $lowerClassName === '$this') {
                        $resolvedClass = $ref->getName();
                    } elseif ($lowerClassName === 'parent') {
                        $parent = $ref->getParentClass();
                        $resolvedClass = $parent !== false ? $parent->getName() : 'parent';
                    } else {
                        $resolvedClass = SpecialTypeResolver::resolveFqcn($className, $ref);
                    }

                    $resolvedKeyNode = SpecialTypeResolver::resolveConstantKeyValue($resolvedClass, $constName);
                    $keyName = $resolvedKeyNode ?? new IdentifierTypeNode($resolvedClass . '::' . $constName);
                } elseif ($keyName instanceof ConstExprStringNode && str_contains($keyName->value, '::')) {
                    [$className, $constName] = explode('::', $keyName->value, 2);
                    $lowerClassName = strtolower($className);

                    if ($lowerClassName === 'self' || $lowerClassName === 'static' || $lowerClassName === '$this') {
                        $resolvedClass = $ref->getName();
                    } elseif ($lowerClassName === 'parent') {
                        $parent = $ref->getParentClass();
                        $resolvedClass = $parent !== false ? $parent->getName() : 'parent';
                    } else {
                        $resolvedClass = SpecialTypeResolver::resolveFqcn($className, $ref);
                    }

                    $resolvedKeyNode = SpecialTypeResolver::resolveConstantKeyValue($resolvedClass, $constName);
                    $keyName = $resolvedKeyNode ?? new ConstExprStringNode($resolvedClass . '::' . $constName, $keyName->quoteType);
                }

                $items[] = new ArrayShapeItemNode(
                    $keyName,
                    $item->optional,
                    self::resolveTypeNodeAst($item->valueType, $ref)
                );
            }

            $unsealed = null;
            if ($n->unsealedType !== null) {
                $unsealedKey = $n->unsealedType->keyType !== null
                    ? self::resolveTypeNodeAst($n->unsealedType->keyType, $ref)
                    : null;
                $unsealedVal = self::resolveTypeNodeAst($n->unsealedType->valueType, $ref);
                $unsealed = new ArrayShapeUnsealedTypeNode($unsealedVal, $unsealedKey);
            }

            if ($n->sealed) {
                return ArrayShapeNode::createSealed($items, $n->kind);
            }

            return ArrayShapeNode::createUnsealed($items, $unsealed, $n->kind);
        }

        if ($n instanceof ObjectShapeNode) {
            $items = [];
            foreach ($n->items as $item) {
                $items[] = new ObjectShapeItemNode(
                    $item->keyName,
                    $item->optional,
                    self::resolveTypeNodeAst($item->valueType, $ref)
                );
            }

            return new ObjectShapeNode($items);
        }

        if ($n instanceof CallableTypeNode) {
            $params = [];
            foreach ($n->parameters as $p) {
                $params[] = new CallableTypeParameterNode(
                    self::resolveTypeNodeAst($p->type, $ref),
                    $p->isReference,
                    $p->isVariadic,
                    $p->parameterName,
                    $p->isOptional
                );
            }

            return new CallableTypeNode(
                $n->identifier,
                $params,
                self::resolveTypeNodeAst($n->returnType, $ref),
                $n->templateTypes
            );
        }

        if ($n instanceof OffsetAccessTypeNode) {
            return new OffsetAccessTypeNode(
                self::resolveTypeNodeAst($n->type, $ref),
                self::resolveTypeNodeAst($n->offset, $ref)
            );
        }

        return $n;
    }
}
