<?php

declare(strict_types=1);

namespace TypePHP\Tests\Internal\Validator;

use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use ReflectionClass;
use ReflectionMethod;
use stdClass;
use TypePHP\Internal\Checker\GeneratorChecker;
use TypePHP\Internal\Checker\MemberAssignChecker;
use TypePHP\Internal\RuntimeTypeChecker;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Validator\ArrayShapeValidator;
use TypePHP\Internal\Validator\GenericValidator;
use TypePHP\Internal\Validator\TypeValidatorRegistry;
use TypePHP\Internal\Validator\UnionValidator;
use TypePHP\Tests\Internal\Validator\ColdFixtures\ColdCompiledReturnTarget;

/**
 * @return ColdCompiledReturnTarget|null
 */
function coldCompileNullableReturnFixture(?object $val): ?object
{
    return $val;
}

afterEach(function (): void {
    Config::reset();
});

describe('Cold-Compile Class Fast-Path Compilation (Without Autoloading)', function () {
    test('compiles unloaded class identifiers directly to class fast paths across all 6 validators without triggering autoloading', function () {
        $unloadedClass = 'TypePHP\\Tests\\Internal\\Validator\\ColdCompiledUnloadedAlpha_' . bin2hex(random_bytes(4));
        $unloadedClassShort = substr($unloadedClass, strrpos($unloadedClass, '\\') + 1);
        $unloadedReturnClass = ColdCompiledReturnTarget::class;

        expect(class_exists($unloadedClass, false))->toBeFalse()
            ->and(class_exists($unloadedReturnClass, false))->toBeFalse()
        ;

        $autoloadedNames = [];
        $autoloadSpy = static function (string $name) use (&$autoloadedNames, $unloadedClass): void {
            if ($name === $unloadedClass) {
                $autoloadedNames[] = $name;
            }
        };
        spl_autoload_register($autoloadSpy);

        $registry = new TypeValidatorRegistry();

        $shapeNode = ArrayShapeNode::createSealed([
            new ArrayShapeItemNode(
                new IdentifierTypeNode('item'),
                false,
                new NullableTypeNode(new IdentifierTypeNode($unloadedClass))
            ),
        ]);

        $genericArrayNode = new GenericTypeNode(
            new IdentifierTypeNode('array'),
            [new IdentifierTypeNode('string'), new IdentifierTypeNode($unloadedClass)]
        );

        $genericNullableArrayNode = new GenericTypeNode(
            new IdentifierTypeNode('array'),
            [
                new IdentifierTypeNode('string'),
                new UnionTypeNode([new IdentifierTypeNode($unloadedClass), new IdentifierTypeNode('null')]),
            ]
        );

        $unionNode = new UnionTypeNode([
            new IdentifierTypeNode($unloadedClass),
            new IdentifierTypeNode('null'),
        ]);

        try {
            // 1. ArrayShapeValidator: first call hits null before class is loaded
            expect($registry->validate(['item' => null], $shapeNode, 'arg'))->toBeNull();

            // 2. GenericValidator: first call passes empty array / null before class is loaded
            expect($registry->validate([], $genericArrayNode, 'arg'))->toBeNull();
            expect($registry->validate(['k' => null], $genericNullableArrayNode, 'arg'))->toBeNull();

            // 3. UnionValidator: first call hits null branch before class is loaded
            expect($registry->validate(null, $unionNode, 'arg'))->toBeNull();

            // 4. RuntimeTypeChecker::compileSimpleReturnOp(): cold compile on unloaded nullable class
            $retCompileOp = new ReflectionMethod(RuntimeTypeChecker::class, 'compileSimpleReturnOp');
            $retCompiled = $retCompileOp->invoke(null, new NullableTypeNode(new IdentifierTypeNode($unloadedClass)));

            // 5. GeneratorChecker::compileCheckOp(): cold compile on unloaded class identifier
            $genCompileOp = new ReflectionMethod(GeneratorChecker::class, 'compileCheckOp');
            $genCompiled = $genCompileOp->invoke(null, new IdentifierTypeNode($unloadedClass));

            // 6. MemberAssignChecker::compileCheckOp(): cold compile on unloaded class identifier
            $memberCompileOp = new ReflectionMethod(MemberAssignChecker::class, 'compileCheckOp');
            $memberCompiled = $memberCompileOp->invoke(null, new IdentifierTypeNode($unloadedClass));
        } finally {
            spl_autoload_unregister($autoloadSpy);
        }

        // Verify zero autoload attempts were triggered by any compiler
        expect($autoloadedNames)->toBe([]);

        // Inspect compiled caches for all 6 validators
        $shapeCacheProp = (new ReflectionClass(ArrayShapeValidator::class))->getProperty('compiledShapeCache');
        /** @var \WeakMap<ArrayShapeNode, array{items: list<array{0: string|int, 1: bool, 2: mixed, 3: int, 4: mixed, 5: bool}>}> $shapeCache */
        $shapeCache = $shapeCacheProp->getValue();
        $shapeCheckClassConst = (new ReflectionClass(ArrayShapeValidator::class))->getConstant('CHECK_CLASS');
        expect($shapeCache[$shapeNode]['items'][0][3])->toBe($shapeCheckClassConst)
            ->and($shapeCache[$shapeNode]['items'][0][4])->toBe($unloadedClass)
        ;

        $genericCacheProp = (new ReflectionClass(GenericValidator::class))->getProperty('compiledGenericCache');
        /** @var \WeakMap<GenericTypeNode, array{0: int, 1: array{valFast: int, valExtra: ?string}}> $genericCache */
        $genericCache = $genericCacheProp->getValue();
        expect($genericCache[$genericArrayNode][1]['valFast'])->toBe(8)
            ->and($genericCache[$genericArrayNode][1]['valExtra'])->toBe($unloadedClass)
            ->and($genericCache[$genericNullableArrayNode][1]['valFast'])->toBe(14)
            ->and($genericCache[$genericNullableArrayNode][1]['valExtra'])->toBe($unloadedClass)
        ;

        $unionCacheProp = (new ReflectionClass(UnionValidator::class))->getProperty('compiledUnionCache');
        /** @var \WeakMap<UnionTypeNode, array{classes: list<string>}> $unionCache */
        $unionCache = $unionCacheProp->getValue();
        expect($unionCache[$unionNode]['classes'])->toBe([$unloadedClass]);

        $paramCheckClassConst = (new ReflectionClass(RuntimeTypeChecker::class))->getConstant('PARAM_CHECK_CLASS');
        expect($retCompiled)->toBe([$paramCheckClassConst, $unloadedClass]);

        $genOpClassConst = (new ReflectionClass(GeneratorChecker::class))->getConstant('OP_CLASS');
        expect($genCompiled)->toBe([$genOpClassConst, $unloadedClass]);

        expect($memberCompiled)->toBe([MemberAssignChecker::OP_CLASS, $unloadedClass]);

        expect(coldCompileNullableReturnFixture(null))->toBeNull();

        // Now define both classes at runtime and verify cached plans accept valid instances & reject invalid ones
        eval("namespace TypePHP\\Tests\\Internal\\Validator; final class {$unloadedClassShort} {}");
        if (! class_exists($unloadedReturnClass, false)) {
            eval('namespace TypePHP\\Tests\\Internal\\Validator\\ColdFixtures; final class ColdCompiledReturnTarget {}');
        }

        $instance = new $unloadedClass();
        $returnInstance = new $unloadedReturnClass();

        expect($registry->validate(['item' => $instance], $shapeNode, 'arg'))->toBeNull()
            ->and($registry->validate(['item' => new stdClass()], $shapeNode, 'arg'))->not->toBeNull()
            ->and($registry->validate(['k' => $instance], $genericArrayNode, 'arg'))->toBeNull()
            ->and($registry->validate(['k' => new stdClass()], $genericArrayNode, 'arg'))->not->toBeNull()
            ->and($registry->validate(['k' => $instance], $genericNullableArrayNode, 'arg'))->toBeNull()
            ->and($registry->validate(['k' => 'bad'], $genericNullableArrayNode, 'arg'))->not->toBeNull()
            ->and($registry->validate($instance, $unionNode, 'arg'))->toBeNull()
            ->and($registry->validate(new stdClass(), $unionNode, 'arg'))->not->toBeNull()
            ->and(coldCompileNullableReturnFixture($returnInstance))->toBe($returnInstance)
        ;
    });

    test('keeps built-in PHPDoc keywords and recursive alias placeholders on fallback path', function () {
        $builtinKeywords = ['numeric-string', 'callable', 'positive-float', 'non-empty-array', 'self', 'static'];

        $genCompileOp = new ReflectionMethod(GeneratorChecker::class, 'compileCheckOp');
        $genFallback = (new ReflectionClass(GeneratorChecker::class))->getConstant('OP_FALLBACK');
        $memberCompileOp = new ReflectionMethod(MemberAssignChecker::class, 'compileCheckOp');
        $retCompileOp = new ReflectionMethod(RuntimeTypeChecker::class, 'compileSimpleReturnOp');
        $retFallback = (new ReflectionClass(RuntimeTypeChecker::class))->getConstant('PARAM_CHECK_FALLBACK');

        foreach ($builtinKeywords as $kw) {
            $node = new IdentifierTypeNode($kw);
            expect($genCompileOp->invoke(null, $node))->toBe([$genFallback, null])
                ->and($memberCompileOp->invoke(null, $node))->toBe([MemberAssignChecker::OP_FALLBACK, null])
                ->and($retCompileOp->invoke(null, $node))->toBe([$retFallback, null])
            ;
        }

        $recursivePlaceholder = new IdentifierTypeNode('RecursiveTree');
        $recursivePlaceholder->setAttribute('typephp_recursive_alias', new IdentifierTypeNode('mixed'));

        expect($genCompileOp->invoke(null, $recursivePlaceholder))->toBe([$genFallback, null])
            ->and($memberCompileOp->invoke(null, $recursivePlaceholder))->toBe([MemberAssignChecker::OP_FALLBACK, null])
            ->and($retCompileOp->invoke(null, $recursivePlaceholder))->toBe([$retFallback, null])
        ;
    });
});
