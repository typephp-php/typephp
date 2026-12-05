<?php

declare(strict_types=1);

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprFalseNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprNullNode;
use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprTrueNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ConstTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use TypePHP\Internal\Validator\TypeValidatorRegistry;

enum DiscriminatorTestEvent
{
    case Created;
    case Deleted;
}

/**
 * @param array{ok: true, data: int}|array{ok: false, error: string} $result
 */
function testBoolDiscriminatedArray(array $result): void
{
}

/**
 * @param array{error: string, data: null}|array{error: null, data: int} $result
 */
function testNullDiscriminatedArray(array $result): void
{
}

/**
 * @param array{code: 1, msg: string}|array{code: '1', id: int} $payload
 */
function testIntVsStringDiscriminatedArray(array $payload): void
{
}

/**
 * @param array{version: 1, ok: true, data: int}|array{version: 1, ok: false, error: string} $payload
 */
function testMultiFieldDiscriminatedArray(array $payload): void
{
}

/**
 * @param array{kind: DiscriminatorTestEvent::Created, id: int}|array{kind: DiscriminatorTestEvent::Deleted, reason: string} $event
 */
function testEnumDiscriminatedArray(array $event): void
{
}

/**
 * @param object{ok: true, data: int}|object{ok: false, error: string} $result
 */
function testBoolDiscriminatedObject(object $result): void
{
}

/**
 * @param object{error: string, data: null}|object{error: null, data: int} $result
 */
function testNullDiscriminatedObject(object $result): void
{
}

describe('Discriminated Union Error Reporting (UnionValidator)', function () {
    describe('Boolean Discriminators (true / false)', function () {
        test('reports the matched false-branch error on array shapes instead of branch 1', function () {
            testBoolDiscriminatedArray(['ok' => true, 'data' => 42]);
            testBoolDiscriminatedArray(['ok' => false, 'error' => 'failed']);

            expect(fn () => testBoolDiscriminatedArray(['ok' => false, 'error' => 123]))
                ->toThrow(TypeError::class, "Argument \$result['error'] must be of type string")
            ;

            expect(fn () => testBoolDiscriminatedArray(['ok' => true, 'data' => 'bad']))
                ->toThrow(TypeError::class, "Argument \$result['data'] must be of type int")
            ;
        });

        test('reports the matched false-branch error on object shapes', function () {
            testBoolDiscriminatedObject((object) ['ok' => true, 'data' => 42]);
            testBoolDiscriminatedObject((object) ['ok' => false, 'error' => 'failed']);

            expect(fn () => testBoolDiscriminatedObject((object) ['ok' => false, 'error' => 123]))
                ->toThrow(TypeError::class, 'Argument $result->error must be of type string')
            ;

            expect(fn () => testBoolDiscriminatedObject((object) ['ok' => true, 'data' => 'bad']))
                ->toThrow(TypeError::class, 'Argument $result->data must be of type int')
            ;
        });

        test('handles explicit ConstTypeNode(ConstExprTrueNode / ConstExprFalseNode / ConstExprNullNode) AST nodes', function () {
            $registry = new TypeValidatorRegistry();

            $boolUnion = new UnionTypeNode([
                ArrayShapeNode::createSealed([
                    new ArrayShapeItemNode(new IdentifierTypeNode('ok'), false, new ConstTypeNode(new ConstExprTrueNode())),
                    new ArrayShapeItemNode(new IdentifierTypeNode('data'), false, new IdentifierTypeNode('int')),
                ]),
                ArrayShapeNode::createSealed([
                    new ArrayShapeItemNode(new IdentifierTypeNode('ok'), false, new ConstTypeNode(new ConstExprFalseNode())),
                    new ArrayShapeItemNode(new IdentifierTypeNode('error'), false, new IdentifierTypeNode('string')),
                ]),
            ]);

            $err = $registry->validate(['ok' => false, 'error' => 123], $boolUnion, 'Result');
            expect($err)->not->toBeNull();
            expect($err?->getMessage())->toContain("Result['error'] must be of type string");

            $nullUnion = new UnionTypeNode([
                ArrayShapeNode::createSealed([
                    new ArrayShapeItemNode(new IdentifierTypeNode('error'), false, new IdentifierTypeNode('string')),
                    new ArrayShapeItemNode(new IdentifierTypeNode('data'), false, new ConstTypeNode(new ConstExprNullNode())),
                ]),
                ArrayShapeNode::createSealed([
                    new ArrayShapeItemNode(new IdentifierTypeNode('error'), false, new ConstTypeNode(new ConstExprNullNode())),
                    new ArrayShapeItemNode(new IdentifierTypeNode('data'), false, new IdentifierTypeNode('int')),
                ]),
            ]);

            $nullErr = $registry->validate(['error' => null, 'data' => 'bad'], $nullUnion, 'Result');
            expect($nullErr)->not->toBeNull();
            expect($nullErr?->getMessage())->toContain("Result['data'] must be of type int");
        });
    });

    describe('Null Discriminators', function () {
        test('reports the matched null-discriminator branch on array shapes', function () {
            testNullDiscriminatedArray(['error' => null, 'data' => 42]);
            testNullDiscriminatedArray(['error' => 'boom', 'data' => null]);

            expect(fn () => testNullDiscriminatedArray(['error' => null, 'data' => 'bad']))
                ->toThrow(TypeError::class, "Argument \$result['data'] must be of type int")
            ;

            expect(fn () => testNullDiscriminatedArray(['error' => 123, 'data' => null]))
                ->toThrow(TypeError::class, "Argument \$result['error'] must be of type string")
            ;
        });

        test('reports the matched null-discriminator branch on object shapes', function () {
            testNullDiscriminatedObject((object) ['error' => null, 'data' => 42]);
            testNullDiscriminatedObject((object) ['error' => 'boom', 'data' => null]);

            expect(fn () => testNullDiscriminatedObject((object) ['error' => null, 'data' => 'bad']))
                ->toThrow(TypeError::class, 'Argument $result->data must be of type int')
            ;

            expect(fn () => testNullDiscriminatedObject((object) ['error' => 123, 'data' => null]))
                ->toThrow(TypeError::class, 'Argument $result->error must be of type string')
            ;
        });
    });

    describe('Strict Type, Multi-Field, and Enum Discriminators', function () {
        test('distinguishes int 1 from string "1" discriminators strictly', function () {
            testIntVsStringDiscriminatedArray(['code' => 1, 'msg' => 'ok']);
            testIntVsStringDiscriminatedArray(['code' => '1', 'id' => 99]);

            expect(fn () => testIntVsStringDiscriminatedArray(['code' => '1', 'id' => 'bad']))
                ->toThrow(TypeError::class, "Argument \$payload['id'] must be of type int")
            ;
        });

        test('checks all literal discriminator fields when a shape shares a common literal field', function () {
            testMultiFieldDiscriminatedArray(['version' => 1, 'ok' => true, 'data' => 10]);
            testMultiFieldDiscriminatedArray(['version' => 1, 'ok' => false, 'error' => 'nope']);

            expect(fn () => testMultiFieldDiscriminatedArray(['version' => 1, 'ok' => false, 'error' => 123]))
                ->toThrow(TypeError::class, "Argument \$payload['error'] must be of type string")
            ;
        });

        test('resolves enum case ConstFetchNode discriminators strictly', function () {
            testEnumDiscriminatedArray(['kind' => DiscriminatorTestEvent::Created, 'id' => 1]);
            testEnumDiscriminatedArray(['kind' => DiscriminatorTestEvent::Deleted, 'reason' => 'expired']);

            expect(fn () => testEnumDiscriminatedArray(['kind' => DiscriminatorTestEvent::Deleted, 'reason' => 123]))
                ->toThrow(TypeError::class, "Argument \$event['reason'] must be of type string")
            ;
        });
    });
});
