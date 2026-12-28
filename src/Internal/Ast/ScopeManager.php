<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use PhpParser\Node;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Docblock\DocblockExtractor;

/**
 * @phpstan-type MemberStep array{0: 'dim'|'prop', 1: Node\Expr|string|null}
 * @phpstan-type TypeAliasConstraint array{kind: 'type', typeString: string, sourceKey: ?string}
 * @phpstan-type PropertyAliasConstraint array{kind: 'property', targetExpr: Node\Expr, propName: string, deducedType: ?string, sourceKey: ?string}
 * @phpstan-type PropDimAliasConstraint array{kind: 'prop_dim', targetExpr: Node\Expr, propName: string, chain: list<MemberStep>, deducedType: ?string, sourceKey: ?string}
 * @phpstan-type VarDimAliasConstraint array{kind: 'var_dim', rootExpr: Node\Expr\Variable, varName: string, rootType: string, chain: list<MemberStep>, deducedType: ?string, sourceKey: ?string}
 * @phpstan-type RefAliasConstraint TypeAliasConstraint|PropertyAliasConstraint|PropDimAliasConstraint|VarDimAliasConstraint
 *
 * @internal Manages lexical scope stack frames, explicit @var annotations, and symmetric by-reference alias groups.
 */
final class ScopeManager
{
    /**
     * In-memory stack of explicit @var type annotations.
     *
     * @var list<array<string, string>>
     */
    private array $scopeStack = [[]];

    /**
     * In-memory stack of inferred variable types (e.g. from $var = new ClassName() or typed parameters).
     * Kept separate from explicit @var contracts to avoid injecting unwanted assignment checks on standard variables.
     *
     * @var list<array<string, string>>
     */
    private array $inferredStack = [[]];

    /**
     * Maps variable names to their active reference equivalence group ID in the current frame (COW across soft scopes).
     *
     * @var list<array<string, int>>
     */
    private array $varRefGroupStack = [[]];

    /**
     * Maps reference group ID -> map of active constraints keyed by sourceKey (or synthetic key).
     *
     * @var list<array<int, array<string, RefAliasConstraint>>>
     */
    private array $refGroupConstraintsStack = [[]];

    /**
     * Maps canonical target slot keys (e.g. 'var:box->value', 'static:Cls::$v') -> active reference group ID.
     *
     * @var list<array<string, int>>
     */
    private array $sourceKeyGroupStack = [[]];

    /**
     * Tracks which scope frames are isolated boundaries (functions, methods, closures).
     *
     * @var list<bool>
     */
    private array $isolatedStack = [false];

    /**
     * Tracks variables registered implicitly (e.g. from foreach propagation) per scope frame.
     *
     * @var list<array<string, true>>
     */
    private array $implicitVarsStack = [[]];

    /**
     * Tracks the current scope frame depth.
     */
    private int $depth = 0;

    private int $nextGroupId = 1;

    /**
     * Unregisters a variable from the current lexical scope frame (e.g. on unset).
     */
    public function unregisterVarType(string $varName): void
    {
        unset($this->scopeStack[$this->depth][$varName]);
        unset($this->inferredStack[$this->depth][$varName]);
        unset($this->implicitVarsStack[$this->depth][$varName]);
        $this->detachVarFromRefGroup($varName);
        $this->onTargetVarMutated($varName);
    }

    public function registerPropertyAlias(string $varName, Node\Expr $targetExpr, string $propName): void
    {
        $this->bindVarToSourceExpr($varName, [
            'kind' => 'property',
            'targetExpr' => $targetExpr,
            'propName' => $propName,
            'deducedType' => null,
            'sourceKey' => null,
        ]);
    }

    public function unregisterPropertyAlias(string $varName): void
    {
        $this->detachVarFromRefGroup($varName);
    }

    /**
     * @return array{targetExpr: Node\Expr, propName: string}|null
     */
    public function getPropertyAlias(string $varName): ?array
    {
        foreach ($this->getRefAliasConstraints($varName) as $constraint) {
            if ($constraint['kind'] === 'property') {
                return [
                    'targetExpr' => $constraint['targetExpr'],
                    'propName' => $constraint['propName'],
                ];
            }
        }

        return null;
    }

    /**
     * Programmatically registers a variable's type into the current scope frame.
     * Preserves explicit inline @var declarations in the current frame unless overwrite is true.
     */
    public function registerVarType(
        string $varName,
        string $typeString,
        bool $overwrite = false,
        bool $isAlias = false,
        bool $isImplicit = false
    ): void {
        if ($isAlias) {
            if ($overwrite) {
                $this->detachVarFromRefGroup($varName);
            } elseif ($this->getExplicitVarType($varName) !== null || $this->getRefAliasConstraints($varName) !== []) {
                return;
            }

            $this->attachConstraintToVar($varName, [
                'kind' => 'type',
                'typeString' => $typeString,
                'sourceKey' => null,
            ]);

            return;
        }

        if (! $overwrite && isset($this->scopeStack[$this->depth][$varName])) {
            return;
        }

        $this->scopeStack[$this->depth][$varName] = $typeString;
        if ($isImplicit) {
            $this->implicitVarsStack[$this->depth][$varName] = true;
        } else {
            unset($this->implicitVarsStack[$this->depth][$varName]);
        }

        if (isset($this->varRefGroupStack[$this->depth][$varName])) {
            $groupId = $this->varRefGroupStack[$this->depth][$varName];
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $varName] = [
                'kind' => 'type',
                'typeString' => $typeString,
                'sourceKey' => 'var:' . $varName,
            ];
        }
    }

    public function isAliasDeducedVar(string $varName): bool
    {
        return $this->getExplicitVarType($varName) === null && $this->getRefAliasConstraints($varName) !== [];
    }

    /**
     * Registers an inferred variable type in the current lexical scope frame.
     */
    public function registerInferredVarType(string $varName, string $typeString): void
    {
        $this->inferredStack[$this->depth][$varName] = $typeString;
    }

    /**
     * Unregisters an inferred variable type from the current lexical scope frame (e.g. on reassignment).
     */
    public function unregisterInferredVarType(string $varName): void
    {
        unset($this->inferredStack[$this->depth][$varName]);
    }

    /**
     * Pushes a new lexical scope frame (O(1) via PHP COW arrays for soft scopes).
     *
     * @param bool $isIsolated Whether this scope is a hard boundary (function, method, closure)
     * @param array<string, string> $initialBindings Initial explicit variable contracts (e.g. captured via 'use')
     * @param array<string, int> $initialVarRefGroups Initial reference group assignments (e.g. by-ref closure captures)
     * @param array<int, array<string, RefAliasConstraint>> $initialRefGroupConstraints Initial reference group constraints
     * @param array<string, int> $initialSourceKeyGroups Initial source key mappings
     */
    public function pushScope(
        bool $isIsolated = false,
        array $initialBindings = [],
        array $initialVarRefGroups = [],
        array $initialRefGroupConstraints = [],
        array $initialSourceKeyGroups = []
    ): void {
        $prevDepth = $this->depth;
        $this->depth++;
        $this->scopeStack[] = $initialBindings;
        $this->inferredStack[] = [];
        $this->isolatedStack[] = $isIsolated;
        $this->implicitVarsStack[] = $isIsolated ? [] : $this->implicitVarsStack[$prevDepth];

        if ($isIsolated) {
            $this->varRefGroupStack[] = $initialVarRefGroups;
            $this->refGroupConstraintsStack[] = $initialRefGroupConstraints;
            $this->sourceKeyGroupStack[] = $initialSourceKeyGroups;
        } else {
            $this->varRefGroupStack[] = $this->varRefGroupStack[$prevDepth];
            $this->refGroupConstraintsStack[] = $this->refGroupConstraintsStack[$prevDepth];
            $this->sourceKeyGroupStack[] = $this->sourceKeyGroupStack[$prevDepth];
        }
    }

    /**
     * Pops the top scope frame, restoring the previous lexical scope (O(1)).
     */
    public function popScope(): void
    {
        if ($this->depth > 0) {
            array_pop($this->scopeStack);
            array_pop($this->inferredStack);
            array_pop($this->varRefGroupStack);
            array_pop($this->refGroupConstraintsStack);
            array_pop($this->sourceKeyGroupStack);
            array_pop($this->isolatedStack);
            array_pop($this->implicitVarsStack);
            $this->depth--;
        }
    }

    /**
     * Extracts all @var tags from a docblock comment and registers them in the current scope frame.
     * Prioritizes @phpstan-var > @psalm-var > @var.
     */
    public function extractVarDocblock(string $docText, ?Node\Expr $expr = null): void
    {
        if (! str_contains($docText, 'var')) {
            return;
        }

        try {
            $phpDocNode = DocblockExtractor::parseDocString($docText);
            $varTags = DocblockExtractor::getVarTags($phpDocNode);

            foreach ($varTags as $varTag) {
                $typeString = (string) $varTag->type;
                $varName = ltrim($varTag->variableName, '$');

                if (
                    $varName === ''
                    && ($expr instanceof Node\Expr\Assign || $expr instanceof Node\Expr\AssignRef)
                    && $expr->var instanceof Node\Expr\Variable
                    && \is_string($expr->var->name)
                ) {
                    $varName = $expr->var->name;
                } elseif ($varName === '' && $expr instanceof Node\Expr\Variable && \is_string($expr->name)) {
                    $varName = $expr->name;
                }

                if ($varName !== '') {
                    $this->scopeStack[$this->depth][$varName] = $typeString;
                    unset($this->implicitVarsStack[$this->depth][$varName]);

                    if (isset($this->varRefGroupStack[$this->depth][$varName])) {
                        $groupId = $this->varRefGroupStack[$this->depth][$varName];
                        $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $varName] = [
                            'kind' => 'type',
                            'typeString' => $typeString,
                            'sourceKey' => 'var:' . $varName,
                        ];
                    }
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore malformed docblocks
        }
    }

    /**
     * Resolves only an explicit @var / foreach / destructuring type for a variable
     * by walking upward through the lexical scope chain, stopping at isolated boundaries.
     */
    public function getExplicitVarType(string $varName): ?string
    {
        for ($i = $this->depth; $i >= 0; $i--) {
            if (isset($this->scopeStack[$i][$varName])) {
                return $this->scopeStack[$i][$varName];
            }

            if ($this->isolatedStack[$i]) {
                break;
            }
        }

        return null;
    }

    /**
     * Returns true if $varName's active @var binding in scope was propagated implicitly (e.g. from foreach).
     */
    public function isImplicitVarType(string $varName): bool
    {
        for ($i = $this->depth; $i >= 0; $i--) {
            if (isset($this->scopeStack[$i][$varName])) {
                return isset($this->implicitVarsStack[$i][$varName]);
            }

            if ($this->isolatedStack[$i]) {
                break;
            }
        }

        return false;
    }

    /**
     * Resolves an explicit variable type, falling back to a deduced reference-alias type if present.
     */
    public function getVarTypeFromScope(string $varName): ?string
    {
        $explicit = $this->getExplicitVarType($varName);
        if ($explicit !== null) {
            return $explicit;
        }

        foreach ($this->getRefAliasConstraints($varName) as $constraint) {
            if ($constraint['kind'] === 'type') {
                return $constraint['typeString'];
            }

            if ($constraint['deducedType'] !== null) {
                return $constraint['deducedType'];
            }
        }

        return null;
    }

    /**
     * Returns all active reference-alias constraints currently attached to $varName's reference group.
     *
     * @return list<RefAliasConstraint>
     */
    public function getRefAliasConstraints(string $varName): array
    {
        $groupId = $this->varRefGroupStack[$this->depth][$varName] ?? null;
        if ($groupId === null) {
            return [];
        }

        return array_values($this->refGroupConstraintsStack[$this->depth][$groupId] ?? []);
    }

    /**
     * Returns all peer constraints in the reference group currently holding $sourceKey, excluding $sourceKey itself.
     *
     * @return list<RefAliasConstraint>
     */
    public function getPeerConstraintsForSourceKey(string $sourceKey): array
    {
        $groupId = $this->sourceKeyGroupStack[$this->depth][$sourceKey] ?? null;
        if ($groupId === null) {
            return [];
        }

        $peers = [];
        foreach ($this->refGroupConstraintsStack[$this->depth][$groupId] ?? [] as $cKey => $constraint) {
            if ($cKey === $sourceKey) {
                continue;
            }
            $peers[] = $constraint;
        }

        return $peers;
    }

    /**
     * Joins $lhsVar into $rhsVar's reference group for `$lhsVar = &$rhsVar`.
     */
    public function joinVarRefGroups(string $lhsVar, string $rhsVar): int
    {
        if ($lhsVar === $rhsVar) {
            return $this->ensureVarRefGroup($lhsVar);
        }

        $this->detachVarFromRefGroup($lhsVar);

        $groupId = $this->ensureVarRefGroup($rhsVar);
        $this->varRefGroupStack[$this->depth][$lhsVar] = $groupId;

        $rhsExplicit = $this->getExplicitVarType($rhsVar);
        if ($rhsExplicit !== null) {
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $rhsVar] = [
                'kind' => 'type',
                'typeString' => $rhsExplicit,
                'sourceKey' => 'var:' . $rhsVar,
            ];
        }

        $lhsExplicit = $this->getExplicitVarType($lhsVar);
        if ($lhsExplicit !== null) {
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $lhsVar] = [
                'kind' => 'type',
                'typeString' => $lhsExplicit,
                'sourceKey' => 'var:' . $lhsVar,
            ];
        }

        return $groupId;
    }

    /**
     * Attaches a non-variable target constraint to $varName's reference group (e.g. `$box->value = &$var`).
     * Detaches $constraint['sourceKey'] from any previously bound group first.
     *
     * @param RefAliasConstraint $constraint
     */
    public function attachConstraintToVar(string $varName, array $constraint): int
    {
        $sourceKey = $constraint['sourceKey'];
        if ($sourceKey !== null) {
            $this->detachSourceKey($sourceKey);
        }

        $groupId = $this->ensureVarRefGroup($varName);

        $explicit = $this->getExplicitVarType($varName);
        if ($explicit !== null) {
            $this->refGroupConstraintsStack[$this->depth][$groupId]['var:' . $varName] = [
                'kind' => 'type',
                'typeString' => $explicit,
                'sourceKey' => 'var:' . $varName,
            ];
        }

        $constraintKey = $sourceKey ?? ('anon:' . $this->nextGroupId++);
        $this->refGroupConstraintsStack[$this->depth][$groupId][$constraintKey] = $constraint;

        if ($sourceKey !== null) {
            $this->sourceKeyGroupStack[$this->depth][$sourceKey] = $groupId;
        }

        return $groupId;
    }

    /**
     * Binds $varName to a non-variable RHS expression (e.g. `$ref = &$box->value`).
     * Joins an existing reference group if $constraint['sourceKey'] is already active.
     *
     * @param RefAliasConstraint $constraint
     */
    public function bindVarToSourceExpr(string $varName, array $constraint): int
    {
        $this->detachVarFromRefGroup($varName);

        $sourceKey = $constraint['sourceKey'];
        if ($sourceKey !== null && isset($this->sourceKeyGroupStack[$this->depth][$sourceKey])) {
            $existingGroupId = $this->sourceKeyGroupStack[$this->depth][$sourceKey];
            $this->varRefGroupStack[$this->depth][$varName] = $existingGroupId;
            $this->refGroupConstraintsStack[$this->depth][$existingGroupId][$sourceKey] = $constraint;

            $explicit = $this->getExplicitVarType($varName);
            if ($explicit !== null) {
                $this->refGroupConstraintsStack[$this->depth][$existingGroupId]['var:' . $varName] = [
                    'kind' => 'type',
                    'typeString' => $explicit,
                    'sourceKey' => 'var:' . $varName,
                ];
            }

            return $existingGroupId;
        }

        return $this->attachConstraintToVar($varName, $constraint);
    }

    /**
     * Handles `$lhsTarget = &$rhsTarget` when both sides are non-variable expressions.
     *
     * @param RefAliasConstraint|null $lhsConstraint
     */
    public function bindSourceToSourceExpr(string $lhsSourceKey, ?array $lhsConstraint, ?string $rhsSourceKey): void
    {
        if ($lhsSourceKey === $rhsSourceKey) {
            return;
        }

        $this->detachSourceKey($lhsSourceKey);

        if ($rhsSourceKey !== null && $lhsConstraint !== null && isset($this->sourceKeyGroupStack[$this->depth][$rhsSourceKey])) {
            $rhsGroupId = $this->sourceKeyGroupStack[$this->depth][$rhsSourceKey];
            $this->refGroupConstraintsStack[$this->depth][$rhsGroupId][$lhsSourceKey] = $lhsConstraint;
            $this->sourceKeyGroupStack[$this->depth][$lhsSourceKey] = $rhsGroupId;
        }
    }

    /**
     * Detaches $varName from its current reference group (e.g. on `$var = &$other` or `unset($var)`).
     */
    public function detachVarFromRefGroup(string $varName): void
    {
        $oldGroupId = $this->varRefGroupStack[$this->depth][$varName] ?? null;
        if ($oldGroupId === null) {
            return;
        }

        unset($this->varRefGroupStack[$this->depth][$varName]);
        unset($this->refGroupConstraintsStack[$this->depth][$oldGroupId]['var:' . $varName]);

        if (! \in_array($oldGroupId, $this->varRefGroupStack[$this->depth], true)) {
            $sourceKeysForGroup = [];
            foreach ($this->sourceKeyGroupStack[$this->depth] as $sKey => $gId) {
                if ($gId === $oldGroupId) {
                    $sourceKeysForGroup[] = $sKey;
                }
            }

            if (\count($sourceKeysForGroup) < 2) {
                unset($this->refGroupConstraintsStack[$this->depth][$oldGroupId]);
                foreach ($sourceKeysForGroup as $sKey) {
                    unset($this->sourceKeyGroupStack[$this->depth][$sKey]);
                }
            }
        }
    }

    /**
     * Detaches a canonical non-variable target slot from its current reference group (e.g. `$box->value = &$other`).
     */
    public function detachSourceKey(string $sourceKey): void
    {
        $oldGroupId = $this->sourceKeyGroupStack[$this->depth][$sourceKey] ?? null;
        if ($oldGroupId === null) {
            return;
        }

        unset($this->sourceKeyGroupStack[$this->depth][$sourceKey]);
        unset($this->refGroupConstraintsStack[$this->depth][$oldGroupId][$sourceKey]);
    }

    /**
     * Updates live property/member constraints when their root variable (e.g. `$box`) is reassigned or unset,
     * downgrading them to statically deduced types so aliases never validate against the wrong object.
     */
    public function onTargetVarMutated(string $varName): void
    {
        $frame = $this->refGroupConstraintsStack[$this->depth];
        if ($frame === []) {
            return;
        }

        $changed = false;

        foreach ($frame as $groupId => $constraints) {
            /** @var array<string, RefAliasConstraint> $updatedConstraints */
            $updatedConstraints = [];
            $groupChanged = false;

            foreach ($constraints as $cKey => $constraint) {
                $affected = false;

                if ($constraint['kind'] === 'property' || $constraint['kind'] === 'prop_dim') {
                    $affected = $this->exprDependsOnVar($constraint['targetExpr'], $varName);
                } elseif ($constraint['kind'] === 'var_dim') {
                    $affected = $constraint['varName'] === $varName;
                }

                if (! $affected) {
                    $updatedConstraints[$cKey] = $constraint;

                    continue;
                }

                $groupChanged = true;
                $changed = true;

                $sourceKey = $constraint['sourceKey'];
                if ($sourceKey !== null) {
                    unset($this->sourceKeyGroupStack[$this->depth][$sourceKey]);
                }

                $deduced = $constraint['deducedType'];
                if ($deduced !== null) {
                    $updatedConstraints[$cKey] = [
                        'kind' => 'type',
                        'typeString' => $deduced,
                        'sourceKey' => null,
                    ];
                }
            }

            if ($groupChanged) {
                $frame[$groupId] = $updatedConstraints;
            }
        }

        if ($changed) {
            $this->refGroupConstraintsStack[$this->depth] = $frame;
        }
    }

    /**
     * Extracts explicit @var bindings and adapted reference-group constraints for entering a Closure.
     * By-value captures inherit only explicit @var types; by-reference captures also inherit adapted alias constraints.
     *
     * @param array<Node\ClosureUse> $uses
     *
     * @return array{
     *     explicitBindings: array<string, string>,
     *     varRefGroups: array<string, int>,
     *     refGroupConstraints: array<int, array<string, RefAliasConstraint>>,
     *     sourceKeyGroups: array<string, int>
     * }
     */
    public function prepareClosureCapture(array $uses, bool $hasThis): array
    {
        /** @var array<string, true> $capturedVarSet */
        $capturedVarSet = [];
        foreach ($uses as $u) {
            if (\is_string($u->var->name)) {
                $capturedVarSet[$u->var->name] = true;
            }
        }

        /** @var array<string, string> $explicitBindings */
        $explicitBindings = [];
        /** @var array<string, int> $varRefGroups */
        $varRefGroups = [];
        /** @var array<int, array<string, RefAliasConstraint>> $refGroupConstraints */
        $refGroupConstraints = [];
        /** @var array<string, int> $sourceKeyGroups */
        $sourceKeyGroups = [];
        /** @var array<int, int> $outerToInnerGroupMap */
        $outerToInnerGroupMap = [];

        foreach ($uses as $u) {
            if (! \is_string($u->var->name)) {
                continue;
            }

            $varName = $u->var->name;
            $outerExplicit = $this->getExplicitVarType($varName);
            if ($outerExplicit !== null) {
                $explicitBindings[$varName] = $outerExplicit;
            }

            if (! $u->byRef) {
                continue;
            }

            $outerGroupId = $this->varRefGroupStack[$this->depth][$varName] ?? null;
            if ($outerGroupId === null) {
                continue;
            }

            if (isset($outerToInnerGroupMap[$outerGroupId])) {
                $varRefGroups[$varName] = $outerToInnerGroupMap[$outerGroupId];

                continue;
            }

            $innerGroupId = $this->nextGroupId++;
            $outerToInnerGroupMap[$outerGroupId] = $innerGroupId;
            $varRefGroups[$varName] = $innerGroupId;

            foreach ($this->refGroupConstraintsStack[$this->depth][$outerGroupId] ?? [] as $cKey => $constraint) {
                $adapted = $this->adaptConstraintForClosure($constraint, $capturedVarSet, $hasThis);
                if ($adapted === null) {
                    continue;
                }

                $refGroupConstraints[$innerGroupId][$cKey] = $adapted;

                if ($adapted['sourceKey'] !== null && $adapted['kind'] !== 'type') {
                    $sourceKeyGroups[$adapted['sourceKey']] = $innerGroupId;
                }
            }
        }

        return [
            'explicitBindings' => $explicitBindings,
            'varRefGroups' => $varRefGroups,
            'refGroupConstraints' => $refGroupConstraints,
            'sourceKeyGroups' => $sourceKeyGroups,
        ];
    }

    /**
     * Resolves an inferred variable type by walking upward through the lexical scope chain,
     * stopping at isolated scope boundaries.
     */
    public function getInferredVarType(string $varName): ?string
    {
        for ($i = $this->depth; $i >= 0; $i--) {
            if (isset($this->inferredStack[$i][$varName])) {
                return $this->inferredStack[$i][$varName];
            }

            if ($this->isolatedStack[$i]) {
                break;
            }
        }

        return null;
    }

    private function ensureVarRefGroup(string $varName): int
    {
        if (isset($this->varRefGroupStack[$this->depth][$varName])) {
            return $this->varRefGroupStack[$this->depth][$varName];
        }

        $groupId = $this->nextGroupId++;
        $this->varRefGroupStack[$this->depth][$varName] = $groupId;
        $this->refGroupConstraintsStack[$this->depth][$groupId] = [];

        return $groupId;
    }

    /**
     * @param RefAliasConstraint $constraint
     * @param array<string, true> $capturedVarSet
     *
     * @return RefAliasConstraint|null
     */
    private function adaptConstraintForClosure(array $constraint, array $capturedVarSet, bool $hasThis): ?array
    {
        if ($constraint['kind'] === 'type') {
            return $constraint;
        }

        if ($constraint['kind'] === 'property') {
            if ($this->exprAvailableInClosure($constraint['targetExpr'], $capturedVarSet, $hasThis)) {
                return $constraint;
            }

            if ($constraint['deducedType'] !== null) {
                return [
                    'kind' => 'type',
                    'typeString' => $constraint['deducedType'],
                    'sourceKey' => $constraint['sourceKey'],
                ];
            }

            return null;
        }

        if ($constraint['kind'] === 'prop_dim') {
            if (
                $this->exprAvailableInClosure($constraint['targetExpr'], $capturedVarSet, $hasThis)
                && $this->chainAvailableInClosure($constraint['chain'], $capturedVarSet, $hasThis)
            ) {
                return $constraint;
            }

            if ($constraint['deducedType'] !== null) {
                return [
                    'kind' => 'type',
                    'typeString' => $constraint['deducedType'],
                    'sourceKey' => $constraint['sourceKey'],
                ];
            }

            return null;
        }

        if (
            isset($capturedVarSet[$constraint['varName']])
            && $this->chainAvailableInClosure($constraint['chain'], $capturedVarSet, $hasThis)
        ) {
            return $constraint;
        }

        if ($constraint['deducedType'] !== null) {
            return [
                'kind' => 'type',
                'typeString' => $constraint['deducedType'],
                'sourceKey' => $constraint['sourceKey'],
            ];
        }

        return null;
    }

    private function exprDependsOnVar(Node\Expr $expr, string $varName): bool
    {
        if ($expr instanceof Node\Expr\Variable) {
            return $expr->name === $varName;
        }

        if ($expr instanceof Node\Expr\PropertyFetch) {
            return $this->exprDependsOnVar($expr->var, $varName)
                || ($expr->name instanceof Node\Expr && $this->exprDependsOnVar($expr->name, $varName));
        }

        if ($expr instanceof Node\Expr\ArrayDimFetch) {
            return $this->exprDependsOnVar($expr->var, $varName)
                || ($expr->dim !== null && $this->exprDependsOnVar($expr->dim, $varName));
        }

        if ($expr instanceof Node\Expr\StaticPropertyFetch) {
            return ($expr->class instanceof Node\Expr && $this->exprDependsOnVar($expr->class, $varName))
                || ($expr->name instanceof Node\Expr && $this->exprDependsOnVar($expr->name, $varName));
        }

        return false;
    }

    /**
     * @param array<string, true> $capturedVarSet
     */
    private function exprAvailableInClosure(Node\Expr $expr, array $capturedVarSet, bool $hasThis): bool
    {
        if ($expr instanceof Node\Expr\ClassConstFetch) {
            return $expr->class instanceof Node\Name
                || $this->exprAvailableInClosure($expr->class, $capturedVarSet, $hasThis);
        }

        if ($expr instanceof Node\Scalar || $expr instanceof Node\Expr\ConstFetch) {
            return true;
        }

        if ($expr instanceof Node\Expr\Variable) {
            if (! \is_string($expr->name)) {
                return false;
            }

            return $expr->name === 'this' ? $hasThis : isset($capturedVarSet[$expr->name]);
        }

        if ($expr instanceof Node\Expr\PropertyFetch) {
            return $this->exprAvailableInClosure($expr->var, $capturedVarSet, $hasThis)
                && ($expr->name instanceof Node\Identifier || $this->exprAvailableInClosure($expr->name, $capturedVarSet, $hasThis));
        }

        if ($expr instanceof Node\Expr\ArrayDimFetch) {
            return $this->exprAvailableInClosure($expr->var, $capturedVarSet, $hasThis)
                && ($expr->dim === null || $this->exprAvailableInClosure($expr->dim, $capturedVarSet, $hasThis));
        }

        return false;
    }

    /**
     * @param list<MemberStep> $chain
     * @param array<string, true> $capturedVarSet
     */
    private function chainAvailableInClosure(array $chain, array $capturedVarSet, bool $hasThis): bool
    {
        foreach ($chain as $step) {
            if ($step[1] instanceof Node\Expr && ! $this->exprAvailableInClosure($step[1], $capturedVarSet, $hasThis)) {
                return false;
            }
        }

        return true;
    }
}
