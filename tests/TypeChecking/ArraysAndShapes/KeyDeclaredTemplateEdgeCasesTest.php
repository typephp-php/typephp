<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\ArraysAndShapes;

use ArrayIterator;
use Generator;
use PhpParser\Node\Scalar\String_;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Ast\Elimination\StaticTypeEvaluator;
use TypePHP\Internal\Ast\TypeDeducer;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Util\Config;

class Phase4Animal
{
}

final class Phase4Dog extends Phase4Animal
{
}

final class Phase4Cat extends Phase4Animal
{
}

final class Phase4Car
{
}

/**
 * @phpstan-type Phase4Config array{host: non-empty-string, port: positive-int}
 */
final class Phase4DependentEdgeCaseService
{
    /**
     * @var class-string-map<T of Phase4Animal, T>
     */
    public array $animals = [];

    /**
     * @var array<K of key-of<Phase4Config>, Phase4Config[K]>
     */
    public array $config = [];

    /**
     * @param array<string, mixed> $initial
     */
    public function mutateLocalClassStringMap(array $initial, string $key, mixed $value): array
    {
        /** @var class-string-map<T of Phase4Animal, T> $map */
        $map = $initial;
        $map[$key] = $value;

        return $map;
    }

    /**
     * @param array<string, mixed> $initial
     */
    public function mutateLocalConfigMap(array $initial, string $key, mixed $value): array
    {
        /** @var array<K of key-of<Phase4Config>, Phase4Config[K]> $cfg */
        $cfg = $initial;
        $cfg[$key] = $value;

        return $cfg;
    }

    public function unsetNonEmptyDependentLastKey(): void
    {
        /** @var non-empty-array<K of 'a'|'b', list<K>> $buckets */
        $buckets = ['a' => ['a']];
        unset($buckets['a']);
    }

    public function unsetClassStringMapKey(): array
    {
        /** @var class-string-map<T of Phase4Animal, T> $map */
        $map = [Phase4Dog::class => new Phase4Dog()];
        unset($map[Phase4Dog::class]);

        return $map;
    }

    /**
     * @param iterable<K of key-of<Phase4Config>, Phase4Config[K]> $entries
     *
     * @return array<string, mixed>
     */
    public function consumeDependentConfigIterable(iterable $entries): array
    {
        $out = [];
        foreach ($entries as $k => $v) {
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * @param iterable<T of class-string<Phase4Animal>, new<T>> $entries
     *
     * @return array<string, object>
     */
    public function consumeDependentClassIterable(iterable $entries): array
    {
        $out = [];
        foreach ($entries as $k => $v) {
            $out[$k] = $v;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $pairs
     *
     * @return Generator<K of key-of<Phase4Config>, Phase4Config[K]>
     */
    public function generateDependentConfig(array $pairs): Generator
    {
        foreach ($pairs as $k => $v) {
            yield $k => $v;
        }
    }

    /**
     * @param array<string, object> $pairs
     *
     * @return Generator<T of class-string<Phase4Animal>, new<T>>
     */
    public function generateDependentClassInstances(array $pairs): Generator
    {
        foreach ($pairs as $k => $v) {
            yield $k => $v;
        }
    }

    public function foreachBucketReassignKey(string $newKey): void
    {
        /** @var array<K of 'a'|'b', list<K>> $buckets */
        $buckets = ['a' => ['a']];

        foreach ($buckets as $k => $v) {
            $k = $newKey;
        }
    }

    /**
     * @param list<mixed> $newVal
     */
    public function foreachBucketReassignValue(array $newVal): void
    {
        /** @var array<K of 'a'|'b', list<K>> $buckets */
        $buckets = ['a' => ['a']];

        foreach ($buckets as $k => $v) {
            $v = $newVal;
        }
    }

    public function foreachClassStringMapReassign(string $newClass, object $newAnimal): void
    {
        /** @var class-string-map<T of Phase4Animal, T> $map */
        $map = [Phase4Dog::class => new Phase4Dog()];

        foreach ($map as $cls => $animal) {
            $cls = $newClass;
            $animal = $newAnimal;
        }
    }

    /**
     * @template K
     *
     * @param array<K of 'a'|'b', K> $buckets
     * @param K $other
     *
     * @return K
     */
    public function outerTemplateShadowedByKey(array $buckets, mixed $other): mixed
    {
        return $other;
    }
}

describe('Key-Declared Templates Secondary Surfaces', function () {
    afterEach(function () {
        Config::reset();
    });

    describe('1. Element Mutations on Local @var and Properties (Full & Hybrid Modes)', function () {
        test('enforces single-element mutations on local @var class-string-map and dependent array in hybrid mode', function () {
            Config::set(['array_validation' => 'hybrid']);
            $service = new Phase4DependentEdgeCaseService();

            $validMap = $service->mutateLocalClassStringMap([], Phase4Dog::class, new Phase4Dog());
            expect($validMap[Phase4Dog::class])->toBeInstanceOf(Phase4Dog::class);

            expect(fn () => $service->mutateLocalClassStringMap([], Phase4Dog::class, new Phase4Cat()))
                ->toThrow(TypeError::class, Phase4Dog::class)
            ;

            expect(fn () => $service->mutateLocalClassStringMap([], Phase4Car::class, new Phase4Car()))
                ->toThrow(TypeError::class, Phase4Animal::class)
            ;

            $validCfg = $service->mutateLocalConfigMap([], 'port', 8080);
            expect($validCfg['port'])->toBe(8080);

            expect(fn () => $service->mutateLocalConfigMap([], 'port', -1))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(fn () => $service->mutateLocalConfigMap([], 'unknown_key', 'x'))
                ->toThrow(TypeError::class, 'key of the specified array shape')
            ;
        });

        test('enforces single-element mutations on typed class properties in hybrid mode', function () {
            Config::set(['array_validation' => 'hybrid']);
            $service = new Phase4DependentEdgeCaseService();

            $service->animals[Phase4Dog::class] = new Phase4Dog();
            expect($service->animals[Phase4Dog::class])->toBeInstanceOf(Phase4Dog::class);

            expect(fn () => $service->animals[Phase4Dog::class] = new Phase4Cat())
                ->toThrow(TypeError::class, Phase4Dog::class)
            ;

            expect(fn () => $service->animals[Phase4Car::class] = new Phase4Car())
                ->toThrow(TypeError::class, Phase4Animal::class)
            ;

            $service->config['port'] = 3306;
            expect($service->config['port'])->toBe(3306);

            expect(fn () => $service->config['port'] = -5)
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(fn () => $service->config['bad_key'] = 'nope')
                ->toThrow(TypeError::class, 'key of the specified array shape')
            ;
        });

        test('handles unset() safety for non-empty dependent array and class-string-map', function () {
            $service = new Phase4DependentEdgeCaseService();

            expect(fn () => $service->unsetNonEmptyDependentLastKey())
                ->toThrow(TypeError::class, 'non-empty array')
            ;

            expect($service->unsetClassStringMapKey())->toBe([]);

            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $csmNode = $typeParser->parse(new TokenIterator($lexer->tokenize('class-string-map<T of ' . Phase4Animal::class . ', T>')));
            $nonEmptyNode = $typeParser->parse(new TokenIterator($lexer->tokenize("non-empty-array<K of 'a'|'b', list<K>>")));

            expect(StaticTypeEvaluator::isUnsetSafe($csmNode, [['dim', Phase4Dog::class]]))->toBeTrue()
                ->and(StaticTypeEvaluator::isUnsetSafe($nonEmptyNode, [['dim', 'a']]))->toBeFalse()
            ;
        });
    });

    describe('2. Lazy Iterables & Generators with Key-Declared Templates', function () {
        test('enforces iterable<K of key-of<Config>, Config[K]> lazily during iteration', function () {
            $service = new Phase4DependentEdgeCaseService();

            $valid = $service->consumeDependentConfigIterable(new ArrayIterator(['host' => 'localhost', 'port' => 5432]));
            expect($valid)->toBe(['host' => 'localhost', 'port' => 5432]);

            expect(fn () => $service->consumeDependentConfigIterable(new ArrayIterator(['port' => -10])))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(fn () => $service->consumeDependentConfigIterable(new ArrayIterator(['invalid' => 'x'])))
                ->toThrow(TypeError::class, 'key of the specified array shape')
            ;
        });

        test('enforces iterable<T of class-string<Phase4Animal>, new<T>> lazily during iteration', function () {
            $service = new Phase4DependentEdgeCaseService();
            $dog = new Phase4Dog();

            $valid = $service->consumeDependentClassIterable(new ArrayIterator([Phase4Dog::class => $dog]));
            expect($valid)->toBe([Phase4Dog::class => $dog]);

            expect(fn () => $service->consumeDependentClassIterable(new ArrayIterator([Phase4Dog::class => new Phase4Cat()])))
                ->toThrow(TypeError::class, Phase4Dog::class)
            ;

            expect(fn () => $service->consumeDependentClassIterable(new ArrayIterator([Phase4Car::class => new Phase4Car()])))
                ->toThrow(TypeError::class, Phase4Animal::class)
            ;
        });

        test('enforces Generator<K of key-of<Config>, Config[K]> and Generator<T of class-string<Animal>, new<T>> on yield', function () {
            $service = new Phase4DependentEdgeCaseService();

            $cfgOut = iterator_to_array($service->generateDependentConfig(['host' => 'db', 'port' => 3306]));
            expect($cfgOut)->toBe(['host' => 'db', 'port' => 3306]);

            expect(fn () => iterator_to_array($service->generateDependentConfig(['port' => 0])))
                ->toThrow(TypeError::class, 'positive-int')
            ;

            expect(fn () => iterator_to_array($service->generateDependentConfig(['unknown' => 'x'])))
                ->toThrow(TypeError::class, 'key of the specified array shape')
            ;

            $dog = new Phase4Dog();
            $clsOut = iterator_to_array($service->generateDependentClassInstances([Phase4Dog::class => $dog]));
            expect($clsOut)->toBe([Phase4Dog::class => $dog]);

            expect(fn () => iterator_to_array($service->generateDependentClassInstances([Phase4Dog::class => new Phase4Cat()])))
                ->toThrow(TypeError::class, Phase4Dog::class)
            ;

            expect(fn () => iterator_to_array($service->generateDependentClassInstances([Phase4Car::class => new Phase4Car()])))
                ->toThrow(TypeError::class, Phase4Animal::class)
            ;
        });
    });

    describe('3. TypeDeducer & Foreach Key/Value Type Propagation', function () {
        test('deduces key, element, and indexed dim types cleanly for class-string-map and key-declared arrays', function () {
            expect(TypeDeducer::deduceKeyType('class-string-map<T of ' . Phase4Animal::class . ', T>'))
                ->toBe('class-string<' . Phase4Animal::class . '>')
                ->and(TypeDeducer::deduceElementType('class-string-map<T of ' . Phase4Animal::class . ', T>'))
                ->toBe(Phase4Animal::class)
                ->and(TypeDeducer::deduceKeyType("array<K of 'a'|'b', list<K>>"))
                ->toBe("('a' | 'b')")
                ->and(TypeDeducer::deduceElementType("array<K of 'a'|'b', list<K>>"))
                ->toBe("list<('a' | 'b')>")
                ->and(TypeDeducer::deduceDimType("array<K of 'a'|'b', list<K>>", new String_('a')))
                ->toBe("list<'a'>")
            ;
        });

        test('propagates widened key and value types into foreach loop variables', function () {
            $service = new Phase4DependentEdgeCaseService();

            $service->foreachBucketReassignKey('b');
            expect(fn () => $service->foreachBucketReassignKey('c'))
                ->toThrow(TypeError::class)
            ;

            $service->foreachBucketReassignValue(['a', 'b']);
            expect(fn () => $service->foreachBucketReassignValue([123]))
                ->toThrow(TypeError::class)
            ;

            $service->foreachClassStringMapReassign(Phase4Cat::class, new Phase4Cat());
            expect(fn () => $service->foreachClassStringMapReassign(Phase4Car::class, new Phase4Cat()))
                ->toThrow(TypeError::class, Phase4Animal::class)
            ;
            expect(fn () => $service->foreachClassStringMapReassign(Phase4Cat::class, new Phase4Car()))
                ->toThrow(TypeError::class, Phase4Animal::class)
            ;
        });
    });

    describe('4. Outer @template Shadowing in ParamChecker Pre-Inference', function () {
        test('does not pollute outer @template K when inner array declares K of bound', function () {
            $service = new Phase4DependentEdgeCaseService();

            expect($service->outerTemplateShadowedByKey(['a' => 'a'], 42))->toBe(42);
            expect($service->outerTemplateShadowedByKey(['b' => 'b'], new Phase4Dog()))->toBeInstanceOf(Phase4Dog::class);
        });
    });

    describe('5. TemplateManager Variance & Alpha-Equivalence', function () {
        test('supports alpha-equivalent invariance and covariant subtyping for class-string-map and key-declared arrays', function () {
            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $parse = static fn (string $t) => $typeParser->parse(new TokenIterator($lexer->tokenize($t)));

            $csmDogT = $parse('class-string-map<T of ' . Phase4Dog::class . ', T>');
            $csmDogU = $parse('class-string-map<U of ' . Phase4Dog::class . ', U>');
            $csmAnimalU = $parse('class-string-map<U of ' . Phase4Animal::class . ', U>');
            $csmCarT = $parse('class-string-map<T of ' . Phase4Car::class . ', T>');
            $plainAnimalMap = $parse('array<class-string<' . Phase4Animal::class . '>, ' . Phase4Animal::class . '>');

            expect(TemplateManager::checkVariance($csmDogT, $csmDogU, GenericTypeNode::VARIANCE_INVARIANT))->toBeTrue()
                ->and(TemplateManager::checkVariance($csmDogT, $csmAnimalU, GenericTypeNode::VARIANCE_COVARIANT))->toBeTrue()
                ->and(TemplateManager::checkVariance($csmDogT, $plainAnimalMap, GenericTypeNode::VARIANCE_COVARIANT))->toBeTrue()
                ->and(TemplateManager::checkVariance($csmAnimalU, $csmDogT, GenericTypeNode::VARIANCE_COVARIANT))->toBeFalse()
                ->and(TemplateManager::checkVariance($csmCarT, $csmAnimalU, GenericTypeNode::VARIANCE_COVARIANT))->toBeFalse()
            ;

            $depK = $parse("array<K of 'a'|'b', list<K>>");
            $depM = $parse("array<M of 'a'|'b', list<M>>");
            $plainArr = $parse("array<'a'|'b', list<'a'|'b'>>");

            expect(TemplateManager::checkVariance($depK, $depM, GenericTypeNode::VARIANCE_INVARIANT))->toBeTrue()
                ->and(TemplateManager::checkVariance($depK, $plainArr, GenericTypeNode::VARIANCE_COVARIANT))->toBeTrue()
            ;
        });
    });
});
