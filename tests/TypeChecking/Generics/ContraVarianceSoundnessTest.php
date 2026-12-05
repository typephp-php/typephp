<?php

declare(strict_types=1);

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprIntegerNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Generics\TemplateManager;

interface VarianceIfaceA
{
}

interface VarianceIfaceB
{
}

final class VarianceDog implements VarianceIfaceA
{
}

/**
 * @template-contravariant T
 */
final class VarianceContravariantConsumer
{
    /**
     * @param T $value
     */
    public function consume(mixed $value): void
    {
    }
}

/**
 * @param VarianceContravariantConsumer<positive-int> $consumer
 */
function acceptContravariantPositiveIntConsumer(VarianceContravariantConsumer $consumer): void
{
}

/**
 * @param VarianceContravariantConsumer<int> $consumer
 */
function acceptContravariantIntConsumer(VarianceContravariantConsumer $consumer): void
{
}

/**
 * @param VarianceContravariantConsumer<VarianceDog> $consumer
 */
function acceptContravariantDogConsumer(VarianceContravariantConsumer $consumer): void
{
}

/**
 * @param VarianceContravariantConsumer<object> $consumer
 */
function acceptContravariantObjectConsumer(VarianceContravariantConsumer $consumer): void
{
}

/**
 * @param VarianceContravariantConsumer<VarianceIfaceA&VarianceIfaceB> $consumer
 */
function acceptContravariantIntersectionConsumer(VarianceContravariantConsumer $consumer): void
{
}

/**
 * @param VarianceContravariantConsumer<VarianceIfaceA> $consumer
 */
function acceptContravariantIfaceAConsumer(VarianceContravariantConsumer $consumer): void
{
}

describe('Generic Contravariance Soundness', function () {
    describe('Contravariant generic consumers enforce supertype direction', function () {
        test('accepts Consumer<int> for Consumer<positive-int> and rejects reversed Consumer<positive-int> for Consumer<int>', function () {
            /** @var VarianceContravariantConsumer<int> $intConsumer */
            $intConsumer = new VarianceContravariantConsumer();
            acceptContravariantPositiveIntConsumer($intConsumer);

            /** @var VarianceContravariantConsumer<positive-int> $posConsumer */
            $posConsumer = new VarianceContravariantConsumer();

            expect(fn () => acceptContravariantIntConsumer($posConsumer))
                ->toThrow(TypeError::class, 'expects VarianceContravariantConsumer<contravariant int>')
            ;
        });

        test('accepts Consumer<object> for Consumer<VarianceDog> and rejects reversed Consumer<VarianceDog> for Consumer<object>', function () {
            /** @var VarianceContravariantConsumer<object> $objConsumer */
            $objConsumer = new VarianceContravariantConsumer();
            acceptContravariantDogConsumer($objConsumer);

            /** @var VarianceContravariantConsumer<VarianceDog> $dogConsumer */
            $dogConsumer = new VarianceContravariantConsumer();

            expect(fn () => acceptContravariantObjectConsumer($dogConsumer))
                ->toThrow(TypeError::class, 'expects VarianceContravariantConsumer<contravariant object>')
            ;
        });

        test('accepts Consumer<VarianceIfaceA> for Consumer<VarianceIfaceA&VarianceIfaceB> and rejects the reverse', function () {
            /** @var VarianceContravariantConsumer<VarianceIfaceA> $aConsumer */
            $aConsumer = new VarianceContravariantConsumer();
            acceptContravariantIntersectionConsumer($aConsumer);

            /** @var VarianceContravariantConsumer<VarianceIfaceA&VarianceIfaceB> $abConsumer */
            $abConsumer = new VarianceContravariantConsumer();

            expect(fn () => acceptContravariantIfaceAConsumer($abConsumer))
                ->toThrow(TypeError::class, 'expects VarianceContravariantConsumer<contravariant VarianceIfaceA>')
            ;
        });
    });

    describe('TemplateManager::checkVariance() contravariant invariants', function () {
        test('handles scalars, ranges, literals, class-strings, object, collections, unions, intersections, and mixed', function () {
            $int = new IdentifierTypeNode('int');
            $posInt = new IdentifierTypeNode('positive-int');
            $string = new IdentifierTypeNode('string');
            $object = new IdentifierTypeNode('object');
            $mixed = new IdentifierTypeNode('mixed');
            $array = new IdentifierTypeNode('array');
            $list = new IdentifierTypeNode('list');
            $dog = new IdentifierTypeNode(VarianceDog::class);
            $intRange = new GenericTypeNode($int, [
                new ConstTypeNode(new ConstExprIntegerNode('1')),
                new ConstTypeNode(new ConstExprIntegerNode('10')),
            ]);
            $classStringDog = new GenericTypeNode(new IdentifierTypeNode('class-string'), [$dog]);
            $fooLit = new ConstTypeNode(new ConstExprStringNode('foo', ConstExprStringNode::SINGLE_QUOTED));
            $intOrString = new UnionTypeNode([$int, $string]);
            $ifaceA = new IdentifierTypeNode(VarianceIfaceA::class);
            $ifaceB = new IdentifierTypeNode(VarianceIfaceB::class);
            $aAndB = new IntersectionTypeNode([$ifaceA, $ifaceB]);

            expect(TemplateManager::checkVariance($int, $posInt, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($posInt, $int, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($int, $intRange, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($intRange, $int, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($string, $fooLit, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($fooLit, $string, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($string, $classStringDog, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($classStringDog, $string, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($object, $dog, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($dog, $object, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($array, $list, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($list, $array, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($ifaceA, $aAndB, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($aAndB, $ifaceA, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($intOrString, $int, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
            expect(TemplateManager::checkVariance($int, $intOrString, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeFalse();

            expect(TemplateManager::checkVariance($mixed, $int, GenericTypeNode::VARIANCE_CONTRAVARIANT))->toBeTrue();
        });
    });
});
