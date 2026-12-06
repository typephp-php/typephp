<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use TypePHP\Exception\TypeError;

class AliasAnimal
{
}

final class AliasDog extends AliasAnimal
{
}

final class AliasCat extends AliasAnimal
{
}

final class AliasCar
{
}

/**
 * Class with the same short name as a template parameter used in ShadowBox<AliasShadowTarget>
 * to verify local alias templates shadow same-namespace class names.
 */
final class AliasShadowTarget
{
}

/**
 * @phpstan-type PosId positive-int
 * @phpstan-type Pair<TFirst, TSecond = TFirst> array{TFirst, TSecond}
 * @phpstan-type IntPair Pair<PosId>
 * @phpstan-type Record<T = PosId> array{id: PosId, data: T}
 * @phpstan-type ApiResponse<TData> array{ok: true, data: TData}|array{ok: false, error: non-empty-string}
 *
 * @psalm-type Wrapped<T> = array{wrapped: T}
 *
 * @phpstan-type IntBox<T of int> array{value: T}
 * @phpstan-type AnimalCage<T of AliasAnimal> array{pet: T}
 * @phpstan-type HierarchyPair<TBase, TChild of TBase> array{parent: TBase, child: TChild}
 * @phpstan-type Tree<T> array{value: T, children: list<Tree<T>>}
 * @phpstan-type EvenNode<T> array{even: T, next?: OddNode<T>}
 * @phpstan-type OddNode<T> array{odd: T, next?: EvenNode<T>}
 * @phpstan-type AliasShadowTarget string
 * @phpstan-type ShadowBox<AliasShadowTarget> array{val: AliasShadowTarget}
 */
final class GenericAliasProvider
{
    /**
     * @var Pair<positive-int, non-empty-string>
     */
    public const DEFAULT_PAIR = [1, 'ok'];

    /**
     * @var Pair<positive-int, non-empty-string>
     */
    public array $pair = [1, 'initial'];

    /**
     * @param Pair<positive-int, non-empty-string> $pair
     *
     * @return Pair<positive-int, non-empty-string>
     */
    public function echoPair(array $pair): array
    {
        return $pair;
    }

    /**
     * @param Pair<positive-int> $pair
     *
     * @return Pair<positive-int>
     */
    public function echoSamePair(array $pair): array
    {
        return $pair;
    }

    /**
     * @param Pair<int, Pair<string, bool>> $nested
     *
     * @return Pair<int, Pair<string, bool>>
     */
    public function echoNestedPair(array $nested): array
    {
        return $nested;
    }

    /**
     * @param IntPair $pair
     */
    public function acceptIntPairAlias(array $pair): void
    {
    }

    /**
     * @param Record $record
     */
    public function acceptDefaultRecord(array $record): void
    {
    }

    /**
     * @param Record<non-empty-string> $record
     */
    public function acceptStringRecord(array $record): void
    {
    }

    /**
     * @param ApiResponse<positive-int> $response
     *
     * @return ApiResponse<positive-int>
     */
    public function handleApiResponse(array $response): array
    {
        return $response;
    }

    /**
     * @param Wrapped<non-empty-string> $wrapped
     */
    public function acceptPsalmWrapped(array $wrapped): void
    {
    }

    /**
     * @param IntBox<positive-int> $box
     */
    public function acceptPositiveIntBox(array $box): void
    {
    }

    /**
     * @param IntBox $box
     */
    public function acceptUnparameterizedIntBox(array $box): void
    {
    }

    /**
     * @param IntBox<string> $box
     */
    public function acceptInvalidIntBoxBound(array $box): void
    {
    }

    /**
     * @param AnimalCage<AliasDog> $cage
     */
    public function acceptDogCage(array $cage): void
    {
    }

    /**
     * @param AnimalCage<AliasCar> $cage
     */
    public function acceptInvalidCageBound(array $cage): void
    {
    }

    /**
     * @param HierarchyPair<AliasAnimal, AliasDog> $pair
     */
    public function acceptHierarchyPair(array $pair): void
    {
    }

    /**
     * @template T
     *
     * @param Pair<T> $pair
     *
     * @return T
     */
    public function firstOfPair(array $pair): mixed
    {
        return $pair[0];
    }

    /**
     * @template T
     *
     * @param Pair<T> $pair
     *
     * @return T
     */
    public function brokenFirstOfPair(array $pair, mixed $wrongReturn): mixed
    {
        return $wrongReturn;
    }

    /**
     * @param Tree<positive-int> $tree
     *
     * @return Tree<positive-int>
     */
    public function acceptPositiveTree(array $tree): array
    {
        return $tree;
    }

    /**
     * @template U
     *
     * @param U $seed
     * @param Tree<U> $tree
     *
     * @return U
     */
    public function acceptGenericTree(mixed $seed, array $tree): mixed
    {
        return $tree['value'];
    }

    /**
     * @param EvenNode<positive-int> $node
     */
    public function acceptMutuallyRecursiveNodes(array $node): void
    {
    }

    /**
     * @param ShadowBox<positive-int> $box
     */
    public function acceptShadowBox(array $box): void
    {
    }

    /**
     * @param AliasShadowTarget $value
     */
    public function acceptPlainShadowAlias(string $value): void
    {
    }

    /**
     * @phpstan-type MethodResult<T> array{ok: true, value: T}
     *
     * @param MethodResult<positive-int> $result
     *
     * @return MethodResult<positive-int>
     */
    public function handleMethodLevelAlias(array $result): array
    {
        return $result;
    }

    /**
     * @param array<int, mixed> $input
     *
     * @return Pair<positive-int, non-empty-string>
     */
    public function validateInlineVar(array $input): array
    {
        /** @var Pair<positive-int, non-empty-string> $localPair */
        $localPair = $input;

        return $localPair;
    }

    public function mutateInlineVarInvalid(): void
    {
        /** @var Pair<positive-int, non-empty-string> $localPair */
        $localPair = [10, 'valid'];
        $localPair[0] = -1;
    }
}

/**
 * @template TItem
 *
 * @phpstan-type BoxedPayload<T> array{item: T}
 */
final class GenericAliasClassTemplateHolder
{
    /**
     * @var BoxedPayload<TItem>
     */
    private array $payload;

    /**
     * @param BoxedPayload<TItem> $payload
     */
    public function __construct(array $payload)
    {
        $this->payload = $payload;
    }

    /**
     * @param BoxedPayload<TItem> $payload
     */
    public function replace(array $payload): void
    {
        $this->payload = $payload;
    }

    /**
     * @return BoxedPayload<TItem>
     */
    public function get(): array
    {
        return $this->payload;
    }
}

/**
 * @phpstan-import-type Pair from GenericAliasProvider
 * @phpstan-import-type Tree from GenericAliasProvider as ImportedTree
 * @phpstan-import-type EvenNode from GenericAliasProvider as ImportedEven
 */
final class GenericAliasImporter
{
    /**
     * @param Pair<positive-int, non-empty-string> $pair
     */
    public function acceptImportedPair(array $pair): void
    {
    }

    /**
     * @param Pair<positive-int> $pair
     */
    public function acceptImportedDefaultPair(array $pair): void
    {
    }

    /**
     * @param ImportedTree<positive-int> $tree
     */
    public function acceptRenamedRecursiveTree(array $tree): void
    {
    }

    /**
     * @param ImportedEven<positive-int> $node
     */
    public function acceptImportedMutualNode(array $node): void
    {
    }
}

/**
 * @phpstan-type FuncPair<TFirst, TSecond = TFirst> array{0: TFirst, 1: TSecond}
 *
 * @param FuncPair<positive-int, non-empty-string> $pair
 *
 * @return FuncPair<positive-int, non-empty-string>
 */
function standaloneGenericAliasFunction(array $pair): array
{
    return $pair;
}

describe('Generic Type Aliases (@phpstan-type Name<T, U = T>)', function () {
    describe('1. Basic Parameterized Aliases, Sequential Defaults & Nesting', function () {
        test('enforces multi-parameter generic alias Pair<TFirst, TSecond>', function () {
            $provider = new GenericAliasProvider();

            expect($provider->echoPair([10, 'hello']))->toBe([10, 'hello']);

            expect(fn () => $provider->echoPair([-1, 'hello']))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(fn () => $provider->echoPair([10, '']))
                ->toThrow(TypeError::class, 'non-empty-string')
            ;
        });

        test('applies sequential default type arguments (TSecond = TFirst)', function () {
            $provider = new GenericAliasProvider();

            expect($provider->echoSamePair([1, 2]))->toBe([1, 2]);

            expect(fn () => $provider->echoSamePair([1, -2]))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('expands nested instantiations of the same generic alias (Pair<int, Pair<string, bool>>)', function () {
            $provider = new GenericAliasProvider();

            expect($provider->echoNestedPair([42, ['ok', true]]))->toBe([42, ['ok', true]]);

            expect(fn () => $provider->echoNestedPair([42, ['ok', 'not_a_bool']]))
                ->toThrow(TypeError::class, 'bool')
            ;
        });

        test('expands plain aliases defined from generic aliases and defaults referencing plain aliases', function () {
            $provider = new GenericAliasProvider();

            $provider->acceptIntPairAlias([1, 2]);
            expect(fn () => $provider->acceptIntPairAlias([1, 0]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            $provider->acceptDefaultRecord(['id' => 1, 'data' => 99]);
            expect(fn () => $provider->acceptDefaultRecord(['id' => 1, 'data' => -5]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            $provider->acceptStringRecord(['id' => 1, 'data' => 'valid']);
            expect(fn () => $provider->acceptStringRecord(['id' => 1, 'data' => '']))
                ->toThrow(TypeError::class, 'non-empty-string')
            ;
        });

        test('enforces union generic alias (ApiResponse<TData>) and @psalm-type with =', function () {
            $provider = new GenericAliasProvider();

            expect($provider->handleApiResponse(['ok' => true, 'data' => 123]))
                ->toBe(['ok' => true, 'data' => 123])
            ;
            expect($provider->handleApiResponse(['ok' => false, 'error' => 'failed']))
                ->toBe(['ok' => false, 'error' => 'failed'])
            ;

            expect(fn () => $provider->handleApiResponse(['ok' => true, 'data' => -1]))
                ->toThrow(TypeError::class, 'positive-int')
            ;
            expect(fn () => $provider->handleApiResponse(['ok' => false, 'error' => '']))
                ->toThrow(TypeError::class, 'non-empty-string')
            ;

            $provider->acceptPsalmWrapped(['wrapped' => 'ok']);
            expect(fn () => $provider->acceptPsalmWrapped(['wrapped' => '']))
                ->toThrow(TypeError::class, 'non-empty-string')
            ;
        });
    });

    describe('2. Upper Bounds (of) & Dependent Bounds', function () {
        test('accepts valid subtypes, falls back to upper bound when omitted, and rejects violated concrete bounds', function () {
            $provider = new GenericAliasProvider();

            $provider->acceptPositiveIntBox(['value' => 10]);
            expect(fn () => $provider->acceptPositiveIntBox(['value' => 0]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            // Omitted arg falls back to bound `int`
            $provider->acceptUnparameterizedIntBox(['value' => -42]);
            expect(fn () => $provider->acceptUnparameterizedIntBox(['value' => 'not_int']))
                ->toThrow(TypeError::class, 'int')
            ;

            // Concrete argument `string` violates `T of int`
            expect(fn () => $provider->acceptInvalidIntBoxBound(['value' => 'hello']))
                ->toThrow(TypeError::class)
            ;
        });

        test('enforces class hierarchy upper bounds and dependent bounds (U of T)', function () {
            $provider = new GenericAliasProvider();

            $provider->acceptDogCage(['pet' => new AliasDog()]);
            expect(fn () => $provider->acceptDogCage(['pet' => new AliasCat()]))
                ->toThrow(TypeError::class, AliasDog::class)
            ;

            // Concrete argument AliasCar violates `T of AliasAnimal`
            expect(fn () => $provider->acceptInvalidCageBound(['pet' => new AliasCar()]))
                ->toThrow(TypeError::class)
            ;

            $provider->acceptHierarchyPair(['parent' => new AliasCat(), 'child' => new AliasDog()]);
            expect(fn () => $provider->acceptHierarchyPair(['parent' => new AliasCat(), 'child' => new AliasCat()]))
                ->toThrow(TypeError::class, AliasDog::class)
            ;
        });
    });

    describe('3. Composition with Method & Class @template', function () {
        test('infers method @template T through generic alias Pair<T> and enforces both param and return', function () {
            $provider = new GenericAliasProvider();

            expect($provider->firstOfPair([10, 20]))->toBe(10)
                ->and($provider->firstOfPair(['a', 'b']))->toBe('a')
            ;

            expect(fn () => $provider->firstOfPair([10, 'mismatch']))
                ->toThrow(TypeError::class, 'int')
            ;

            expect(fn () => $provider->brokenFirstOfPair([10, 20], 'wrong_return'))
                ->toThrow(TypeError::class, 'int')
            ;
        });

        test('composes generic type alias with reified class-level @template', function () {
            $holder = new GenericAliasClassTemplateHolder(['item' => 42]);

            expect($holder->get())->toBe(['item' => 42]);

            $holder->replace(['item' => 99]);
            expect($holder->get())->toBe(['item' => 99]);

            expect(fn () => $holder->replace(['item' => 'not_an_int']))
                ->toThrow(TypeError::class, 'int')
            ;
        });
    });

    describe('4. Recursive & Mutually Recursive Generic Type Aliases', function () {
        test('validates arbitrarily nested recursive Tree<positive-int> and rejects deep leaf violations', function () {
            $provider = new GenericAliasProvider();

            $validTree = [
                'value' => 1,
                'children' => [
                    [
                        'value' => 2,
                        'children' => [
                            ['value' => 3, 'children' => []],
                        ],
                    ],
                ],
            ];
            expect($provider->acceptPositiveTree($validTree))->toBe($validTree);

            $invalidTree = [
                'value' => 1,
                'children' => [
                    [
                        'value' => 2,
                        'children' => [
                            ['value' => -5, 'children' => []],
                        ],
                    ],
                ],
            ];
            expect(fn () => $provider->acceptPositiveTree($invalidTree))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('substitutes outer @template U into cyclic targets of recursive Tree<U>', function () {
            $provider = new GenericAliasProvider();

            $validIntTree = [
                'value' => 1,
                'children' => [
                    [
                        'value' => 2,
                        'children' => [
                            ['value' => 3, 'children' => []],
                        ],
                    ],
                ],
            ];
            expect($provider->acceptGenericTree(10, $validIntTree))->toBe(1);

            $invalidDeepLeafTree = [
                'value' => 1,
                'children' => [
                    [
                        'value' => 2,
                        'children' => [
                            ['value' => 'not_an_int', 'children' => []],
                        ],
                    ],
                ],
            ];
            expect(fn () => $provider->acceptGenericTree(10, $invalidDeepLeafTree))
                ->toThrow(TypeError::class, 'int')
            ;
        });

        test('validates mutually recursive generic aliases (EvenNode<T> <-> OddNode<T>)', function () {
            $provider = new GenericAliasProvider();

            $validChain = [
                'even' => 2,
                'next' => [
                    'odd' => 3,
                    'next' => [
                        'even' => 4,
                    ],
                ],
            ];
            $provider->acceptMutuallyRecursiveNodes($validChain);
            expect(true)->toBeTrue();

            $invalidDeepEven = [
                'even' => 2,
                'next' => [
                    'odd' => 3,
                    'next' => [
                        'even' => -4,
                    ],
                ],
            ];
            expect(fn () => $provider->acceptMutuallyRecursiveNodes($invalidDeepEven))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });
    });

    describe('5. Cross-Class @phpstan-import-type (Direct, Renamed & Recursive)', function () {
        test('enforces imported generic aliases with explicit and defaulted arguments', function () {
            $importer = new GenericAliasImporter();

            $importer->acceptImportedPair([5, 'ok']);
            expect(fn () => $importer->acceptImportedPair([-5, 'ok']))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            $importer->acceptImportedDefaultPair([5, 6]);
            expect(fn () => $importer->acceptImportedDefaultPair([5, -6]))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('enforces imported and renamed self-recursive Tree alias (as ImportedTree)', function () {
            $importer = new GenericAliasImporter();

            $importer->acceptRenamedRecursiveTree([
                'value' => 1,
                'children' => [
                    ['value' => 2, 'children' => []],
                ],
            ]);

            expect(fn () => $importer->acceptRenamedRecursiveTree([
                'value' => 1,
                'children' => [
                    ['value' => -9, 'children' => []],
                ],
            ]))->toThrow(TypeError::class, 'positive-int');
        });

        test('enforces imported mutually recursive alias even when sibling alias is not explicitly imported', function () {
            $importer = new GenericAliasImporter();

            $importer->acceptImportedMutualNode([
                'even' => 2,
                'next' => [
                    'odd' => 3,
                    'next' => [
                        'even' => 4,
                    ],
                ],
            ]);

            expect(fn () => $importer->acceptImportedMutualNode([
                'even' => 2,
                'next' => [
                    'odd' => -3,
                ],
            ]))->toThrow(TypeError::class, 'positive-int');
        });
    });

    describe('6. Method-Level, Function-Level, Inline @var, Properties & Constants', function () {
        test('enforces method-level and standalone function-level generic type aliases', function () {
            $provider = new GenericAliasProvider();

            expect($provider->handleMethodLevelAlias(['ok' => true, 'value' => 10]))
                ->toBe(['ok' => true, 'value' => 10])
            ;
            expect(fn () => $provider->handleMethodLevelAlias(['ok' => true, 'value' => -1]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(standaloneGenericAliasFunction([7, 'seven']))->toBe([7, 'seven']);
            expect(fn () => standaloneGenericAliasFunction([0, 'zero']))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('enforces inline @var local variables, mutations, class properties, and constants', function () {
            $provider = new GenericAliasProvider();

            expect(GenericAliasProvider::DEFAULT_PAIR)->toBe([1, 'ok']);

            expect($provider->validateInlineVar([10, 'valid']))->toBe([10, 'valid']);
            expect(fn () => $provider->validateInlineVar([-10, 'valid']))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(fn () => $provider->mutateInlineVarInvalid())
                ->toThrow(TypeError::class, 'positive-int')
            ;

            $provider->pair = [5, 'updated'];
            expect($provider->pair)->toBe([5, 'updated']);

            expect(fn () => $provider->pair = [5, ''])
                ->toThrow(TypeError::class, 'non-empty-string')
            ;
        });
    });

    describe('7. Template Parameter Shadowing', function () {
        test('local generic alias template shadows both plain aliases and same-namespace classes', function () {
            $provider = new GenericAliasProvider();

            $provider->acceptShadowBox(['val' => 42]);
            expect(fn () => $provider->acceptShadowBox(['val' => 'string_should_fail']))
                ->toThrow(TypeError::class, 'positive-int')
            ;
            expect(fn () => $provider->acceptShadowBox(['val' => new AliasShadowTarget()]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            $provider->acceptPlainShadowAlias('plain_string_ok');
            expect(true)->toBeTrue();
        });
    });
});
