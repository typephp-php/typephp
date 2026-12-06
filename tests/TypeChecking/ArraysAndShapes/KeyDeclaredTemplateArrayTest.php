<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\ArraysAndShapes;

use stdClass;
use TypePHP\Exception\TypeError;

class MapAnimal
{
}

final class MapDog extends MapAnimal
{
}

final class MapCat extends MapAnimal
{
}

final class MapCar
{
}

/**
 * @template T
 */
final class MapRepository
{
    /**
     * @param T $entity
     */
    public function __construct(public mixed $entity)
    {
    }
}

/**
 * Class sharing name with local key template `K` to verify namespace shadowing.
 */
final class K
{
}

/**
 * @phpstan-type AppConfig array{host: non-empty-string, port: positive-int, debug?: bool}
 * @phpstan-type NestedConfig array{db: array{host: non-empty-string, port: positive-int}, cache: array{ttl: positive-int}}
 * @phpstan-type TypedConfigMap<TConfig> array<K of key-of<TConfig>, TConfig[K]>
 * @phpstan-type ServiceRegistry<TBase of object> class-string-map<T of TBase, T>
 */
final class KeyDeclaredTemplateService
{
    public const ENTITY_MAP = [
        'dog' => MapDog::class,
        'cat' => MapCat::class,
    ];

    /**
     * @var class-string-map<T of MapAnimal, T>
     */
    public array $animals = [];

    /**
     * @param class-string-map<T of MapAnimal, T> $map
     *
     * @return class-string-map<T of MapAnimal, T>
     */
    public function acceptAnimalMap(array $map): array
    {
        return $map;
    }

    /**
     * @param class-string-map<T, T> $map
     */
    public function acceptUnboundedClassStringMap(array $map): void
    {
    }

    /**
     * @param class-string-map<T of MapAnimal, list<T>> $grouped
     */
    public function acceptGroupedAnimalMap(array $grouped): void
    {
    }

    /**
     * @param class-string-map<T of MapAnimal, MapRepository<T>> $repos
     */
    public function acceptGenericRepoMap(array $repos): void
    {
    }

    /**
     * @param array<T of class-string<MapAnimal>, new<T>> $map
     */
    public function acceptDesugaredClassStringMap(array $map): void
    {
    }

    /**
     * @param array<K of key-of<AppConfig>, AppConfig[K]> $overrides
     *
     * @return array<K of key-of<AppConfig>, AppConfig[K]>
     */
    public function acceptConfigOverrides(array $overrides): array
    {
        return $overrides;
    }

    /**
     * @param non-empty-array<K of 'a'|'b', list<K>> $buckets
     */
    public function acceptNonEmptyLiteralBuckets(array $buckets): void
    {
    }

    /**
     * @param array<K of key-of<self::ENTITY_MAP>, new<self::ENTITY_MAP[K]>> $instances
     */
    public function acceptConstClassMapInstances(array $instances): void
    {
    }

    /**
     * @param array<K of key-of<NestedConfig>, array<M of key-of<NestedConfig[K]>, NestedConfig[K][M]>> $nested
     */
    public function acceptNestedDependentMap(array $nested): void
    {
    }

    /**
     * @param array{version: positive-int, ...<K of key-of<AppConfig>, AppConfig[K]>} $payload
     */
    public function acceptUnsealedDependentShape(array $payload): void
    {
    }

    /**
     * @param array<K of 'port'|'host', (K is 'port' ? positive-int : non-empty-string)> $entries
     */
    public function acceptConditionalDependentMap(array $entries): void
    {
    }

    /**
     * @param TypedConfigMap<AppConfig> $overrides
     */
    public function acceptGenericAliasConfigMap(array $overrides): void
    {
    }

    /**
     * @param ServiceRegistry<MapAnimal> $registry
     */
    public function acceptGenericAliasServiceRegistry(array $registry): void
    {
    }

    /**
     * @template TBase of object
     *
     * @param class-string<TBase> $base
     * @param class-string-map<T of TBase, T> $map
     */
    public function acceptOuterTemplateBoundMap(string $base, array $map): void
    {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function checkInlineDependentVar(array $input): void
    {
        /** @var array<K of key-of<AppConfig>, AppConfig[K]> $cfg */
        $cfg = $input;
    }
}

describe('Key-Declared Dependent Templates (TemplateDeclarationTypeNode)', function () {
    describe('1. class-string-map<T of X, V> and array<T of class-string<X>, new<T>>', function () {
        test('enforces class-string-map<T of MapAnimal, T> for valid and mismatched entries', function () {
            $service = new KeyDeclaredTemplateService();

            $valid = [
                MapDog::class => new MapDog(),
                MapCat::class => new MapCat(),
            ];
            expect($service->acceptAnimalMap([]))->toBe([])
                ->and($service->acceptAnimalMap($valid))->toBe($valid)
            ;

            // Key violates `of MapAnimal`
            expect(fn () => $service->acceptAnimalMap([MapCar::class => new MapCar()]))
                ->toThrow(TypeError::class, MapAnimal::class)
            ;

            // Value instance does not match key class (MapCat stored under MapDog::class)
            expect(fn () => $service->acceptAnimalMap([MapDog::class => new MapCat()]))
                ->toThrow(TypeError::class, MapDog::class)
            ;

            // Non-class-string key
            expect(fn () => $service->acceptAnimalMap(['not_a_class' => new MapDog()]))
                ->toThrow(TypeError::class, 'class-string')
            ;
        });

        test('supports unbounded class-string-map<T, T> defaulting bound to object', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptUnboundedClassStringMap([
                stdClass::class => new stdClass(),
                MapCar::class => new MapCar(),
            ]);
            expect(true)->toBeTrue();

            expect(fn () => $service->acceptUnboundedClassStringMap([
                stdClass::class => new MapCar(),
            ]))->toThrow(TypeError::class, stdClass::class);
        });

        test('supports complex value types referencing T (list<T> and generic Repository<T>)', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptGroupedAnimalMap([
                MapDog::class => [new MapDog(), new MapDog()],
                MapCat::class => [new MapCat()],
            ]);

            expect(fn () => $service->acceptGroupedAnimalMap([
                MapDog::class => [new MapDog(), new MapCat()],
            ]))->toThrow(TypeError::class, MapDog::class);

            $service->acceptGenericRepoMap([
                MapDog::class => new MapRepository(new MapDog()),
                MapCat::class => new MapRepository(new MapCat()),
            ]);

            expect(fn () => $service->acceptGenericRepoMap([
                MapDog::class => new MapRepository(new MapCat()),
            ]))->toThrow(TypeError::class);
        });

        test('enforces desugared form array<T of class-string<MapAnimal>, new<T>> identically', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptDesugaredClassStringMap([
                MapDog::class => new MapDog(),
                MapCat::class => new MapCat(),
            ]);

            expect(fn () => $service->acceptDesugaredClassStringMap([
                MapDog::class => new MapCat(),
            ]))->toThrow(TypeError::class, MapDog::class);

            expect(fn () => $service->acceptDesugaredClassStringMap([
                MapCar::class => new MapCar(),
            ]))->toThrow(TypeError::class, MapAnimal::class);
        });
    });

    describe('2. array<K of key-of<Config>, Config[K]> & Dependent Maps', function () {
        test('enforces partial config overrides against shape alias Config[K]', function () {
            $service = new KeyDeclaredTemplateService();

            expect($service->acceptConfigOverrides([]))->toBe([])
                ->and($service->acceptConfigOverrides(['host' => '127.0.0.1', 'port' => 3306, 'debug' => true]))
                ->toBe(['host' => '127.0.0.1', 'port' => 3306, 'debug' => true])
            ;

            // Unknown key not in key-of<AppConfig>
            expect(fn () => $service->acceptConfigOverrides(['unknown' => 'x']))
                ->toThrow(TypeError::class, 'key of the specified array shape')
            ;

            // Wrong value type for 'port' (positive-int)
            expect(fn () => $service->acceptConfigOverrides(['port' => -1]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            // Wrong value type for 'host' (non-empty-string)
            expect(fn () => $service->acceptConfigOverrides(['host' => '']))
                ->toThrow(TypeError::class, 'non-empty-string')
            ;
        });

        test('enforces non-empty-array<K of \'a\'|\'b\', list<K>>', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptNonEmptyLiteralBuckets([
                'a' => ['a', 'a'],
                'b' => ['b'],
            ]);

            // Empty array rejected
            expect(fn () => $service->acceptNonEmptyLiteralBuckets([]))
                ->toThrow(TypeError::class, 'non-empty array')
            ;

            // Key 'c' rejected
            expect(fn () => $service->acceptNonEmptyLiteralBuckets(['c' => ['c']]))
                ->toThrow(TypeError::class)
            ;

            // Element 'b' inside bucket 'a' rejected (must match literal 'a')
            expect(fn () => $service->acceptNonEmptyLiteralBuckets(['a' => ['a', 'b']]))
                ->toThrow(TypeError::class, "literal 'a'")
            ;
        });

        test('enforces constant array + new<self::ENTITY_MAP[K]> and nested dependent maps', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptConstClassMapInstances([
                'dog' => new MapDog(),
                'cat' => new MapCat(),
            ]);

            expect(fn () => $service->acceptConstClassMapInstances([
                'dog' => new MapCat(),
            ]))->toThrow(TypeError::class, MapDog::class);

            $service->acceptNestedDependentMap([
                'db' => ['host' => 'localhost', 'port' => 5432],
                'cache' => ['ttl' => 60],
            ]);

            expect(fn () => $service->acceptNestedDependentMap([
                'db' => ['port' => -5],
            ]))->toThrow(TypeError::class, 'positive-int');

            expect(fn () => $service->acceptNestedDependentMap([
                'cache' => ['host' => 'wrong_section'],
            ]))->toThrow(TypeError::class, 'key of the specified array shape');
        });
    });

    describe('3. Unsealed Dependent Array Shapes, Conditionals, Generic Aliases & Outer Templates', function () {
        test('enforces array{version: positive-int, ...<K of key-of<AppConfig>, AppConfig[K]>}', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptUnsealedDependentShape([
                'version' => 1,
                'host' => 'db.local',
                'port' => 5432,
            ]);

            expect(fn () => $service->acceptUnsealedDependentShape([
                'version' => -1,
            ]))->toThrow(TypeError::class, 'positive-int');

            expect(fn () => $service->acceptUnsealedDependentShape([
                'version' => 1,
                'port' => 'not_an_int',
            ]))->toThrow(TypeError::class, 'positive-int');

            expect(fn () => $service->acceptUnsealedDependentShape([
                'version' => 1,
                'invalid_extra' => 'nope',
            ]))->toThrow(TypeError::class, "extra key 'invalid_extra'");
        });

        test('enforces conditional value types dependent on key template K', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptConditionalDependentMap([
                'port' => 8080,
                'host' => 'example.com',
            ]);

            expect(fn () => $service->acceptConditionalDependentMap([
                'port' => '8080',
            ]))->toThrow(TypeError::class, 'positive-int');

            expect(fn () => $service->acceptConditionalDependentMap([
                'host' => '',
            ]))->toThrow(TypeError::class, 'non-empty-string');
        });

        test('composes generic type aliases with dependent maps, outer @template bounds, properties, and inline @var', function () {
            $service = new KeyDeclaredTemplateService();

            $service->acceptGenericAliasConfigMap(['host' => 'ok', 'port' => 80]);
            expect(fn () => $service->acceptGenericAliasConfigMap(['port' => 0]))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            $service->acceptGenericAliasServiceRegistry([MapDog::class => new MapDog()]);
            expect(fn () => $service->acceptGenericAliasServiceRegistry([MapDog::class => new MapCat()]))
                ->toThrow(TypeError::class, MapDog::class)
            ;

            $service->acceptOuterTemplateBoundMap(MapAnimal::class, [MapDog::class => new MapDog()]);
            expect(fn () => $service->acceptOuterTemplateBoundMap(MapAnimal::class, [MapCar::class => new MapCar()]))
                ->toThrow(TypeError::class, MapAnimal::class)
            ;

            $service->animals = [MapDog::class => new MapDog()];
            expect(fn () => $service->animals = [MapDog::class => new MapCat()])
                ->toThrow(TypeError::class, MapDog::class)
            ;

            $service->checkInlineDependentVar(['port' => 443]);
            expect(fn () => $service->checkInlineDependentVar(['port' => -443]))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });
    });
});
