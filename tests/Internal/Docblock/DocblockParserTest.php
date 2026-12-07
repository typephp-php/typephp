<?php

declare(strict_types=1);

use PHPStan\PhpDocParser\Ast\ConstExpr\ConstExprStringNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayShapeUnsealedTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ArrayTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\CallableTypeParameterNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IntersectionTypeNode;
use PHPStan\PhpDocParser\Ast\Type\NullableTypeNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeItemNode;
use PHPStan\PhpDocParser\Ast\Type\ObjectShapeNode;
use PHPStan\PhpDocParser\Ast\Type\OffsetAccessTypeNode;
use PHPStan\PhpDocParser\Ast\Type\UnionTypeNode;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use TypePHP\Internal\Docblock\DocblockExtractor;
use TypePHP\Internal\Docblock\DocblockParser;
use TypePHP\Internal\Util\Config;
use TypePHP\Tests\Fixtures\IgnoreTags\IgnoredMethod;
use TypePHP\Tests\Fixtures\Services\ChildMagicMethodService;
use TypePHP\Tests\Fixtures\Services\UserService;
use TypePHP\Tests\Fixtures\Types\ChildMagicPropertyFixture;
use TypePHP\Tests\Fixtures\Types\ConfiguredProperty;
use TypePHP\Tests\Fixtures\Types\HookedInterfaceImplementation;
use TypePHP\Tests\Fixtures\Types\MagicMethodFixture;
use TypePHP\Tests\Fixtures\Types\MagicPropertyFixture;
use TypePHP\Tests\Fixtures\Types\NestedAliasService;
use TypePHP\Tests\Fixtures\Types\NonCpmStrings;

/**
 * @param mixed &$id
 *
 * @param-out positive-int $id
 */
function sampleParamOutDocblockFunction(mixed &$id): void
{
}

/**
 * @phpstan-type ParserFnId positive-int
 * @phpstan-type ParserFnBox array{id: ParserFnId}
 *
 * @template T of ParserFnBox = ParserFnBox
 *
 * @param T $box
 *
 * @return T
 */
function typephpTestParserAliasSourceFunc(array $box): array
{
    return $box;
}

/**
 * @phpstan-import-type ParserFnBox from function typephpTestParserAliasSourceFunc as ImportedFnBox
 *
 * @param ImportedFnBox $box
 *
 * @return ImportedFnBox
 */
function typephpTestParserAliasConsumerFunc(array $box): array
{
    return $box;
}

/**
 * @phpstan-type EnclosingFnAlias positive-int
 */
function typephpTestParserAnonClassFactory(): array
{
    $inheriting = new class () {
        /**
         * @param EnclosingFnAlias $id
         */
        public function accept(int $id): int
        {
            return $id;
        }
    };

    /** @phpstan-type EnclosingFnAlias non-empty-string */
    $shadowing = new class () {
        /**
         * @param EnclosingFnAlias $label
         */
        public function accept(string $label): string
        {
            return $label;
        }
    };

    return [$inheriting, $shadowing];
}

class TypePHPTestParserParentShadow
{
    /**
     * @phpstan-type SharedStatus 'parent_method'
     *
     * @param SharedStatus $status
     *
     * @return SharedStatus
     */
    public function check(string $status): string
    {
        return $status;
    }
}

/**
 * @phpstan-type SharedStatus 'class_level'
 * @phpstan-type SharedLabel non-empty-string
 */
final class TypePHPTestParserMethodShadowFixture extends TypePHPTestParserParentShadow
{
    /**
     * @phpstan-type SharedStatus 'child_method'
     *
     * @phpstan-import-type ParserFnId from function typephpTestParserAliasSourceFunc as SharedLabel
     *
     * @param SharedStatus $status
     * @param SharedLabel $label
     *
     * @return SharedStatus
     */
    public function check(string $status, int $label = 1): string
    {
        return $status;
    }

    /**
     * @param SharedStatus $status
     */
    public function sibling(string $status): void
    {
    }
}

describe('DocblockParser Unit Tests', function () {
    beforeEach(function () {
        Config::reset();
        DocblockParser::reset();
    });

    afterEach(function () {
        Config::reset();
        DocblockParser::reset();
    });

    describe('Function and Method Parsing (parse)', function () {
        test('parses class method contracts and caches results', function () {
            $target = UserService::class . '::find';

            $contract1 = DocblockParser::parse($target);
            $contract2 = DocblockParser::parse($target);

            expect($contract1)->toBeArray()
                ->and($contract1['types'])->toHaveKey('id')
                ->and($contract1['return'])->not()->toBeNull()
                ->and($contract1)->toBe($contract2)
            ;
        });

        test('parses function with @param-out contracts', function () {
            $contract = DocblockParser::parse('sampleParamOutDocblockFunction');

            expect($contract['hasParamOutContract'])->toBeTrue()
                ->and($contract['paramOuts'])->toHaveKey('id')
                ->and((string) $contract['paramOuts']['id'])->toBe('positive-int')
            ;
        });

        test('parses standalone global/namespaced functions', function () {
            $target = 'TypePHP\Tests\Fixtures\Functions\calculateDiscount';

            $contract = DocblockParser::parse($target);

            expect($contract['types'])->toHaveKey('price')
                ->and($contract['types'])->toHaveKey('percentage')
                ->and((string) $contract['types']['price'])->toBe('positive-int')
                ->and($contract['return'])->not()->toBeNull()
                ->and((string) $contract['return'])->toBe('positive-int')
            ;
        });

        test('returns empty contract array for non-existent classes or functions', function () {
            $contract = DocblockParser::parse('NonExistentClass12345::method');

            expect($contract['types'])->toBeEmpty()
                ->and($contract['templates'])->toBeEmpty()
                ->and($contract['return'])->toBeNull()
                ->and($contract['aliases'])->toBeEmpty()
            ;
        });

        test('returns class-level templates and aliases when class has no requested method', function () {
            $target = NestedAliasService::class . '::nonExistentMethod';

            $contract = DocblockParser::parse($target);

            expect($contract['types'])->toBeEmpty()
                ->and($contract['aliases'])->toHaveKey('LocalId')
                ->and($contract['aliases'])->toHaveKey('LocalRecordShape')
            ;
        });

        test('falls back to property @var docblock for constructor property promotion', function () {
            $target = NonCpmStrings::class . '::__construct';
            $contract = DocblockParser::parse($target);

            expect($contract['types'])->toHaveKey('strings')
                ->and($contract['types']['strings'])->toBeInstanceOf(ArrayTypeNode::class)
            ;
        });
    });

    describe('Property Contract Parsing (parseProperty)', function () {
        test('parses instance and static property @var docblocks', function () {
            $instanceProp = DocblockParser::parseProperty(ConfiguredProperty::class, 'numbers');
            expect($instanceProp)->toBeInstanceOf(ArrayTypeNode::class);

            $staticProp = DocblockParser::parseProperty(ConfiguredProperty::class, 'staticTitle');
            expect($staticProp)->toBeInstanceOf(IdentifierTypeNode::class)
                ->and($staticProp->name)->toBe('string')
            ;
        });

        test('parses interface property docblocks', function () {
            if (PHP_VERSION_ID < 80400) {
                expect(true)->toBeTrue();

                return;
            }

            $readOnlyProp = DocblockParser::parseProperty(HookedInterfaceImplementation::class, 'readOnlyProp');

            expect($readOnlyProp)->not()->toBeNull()
                ->and((string) $readOnlyProp)->toBe('positive-int')
            ;
        });

        test('parses class-level magic @property docblocks', function () {
            $magicScore = DocblockParser::parseProperty(MagicPropertyFixture::class, 'magicScore');
            expect((string) $magicScore)->toBe('positive-int');

            $magicName = DocblockParser::parseProperty(MagicPropertyFixture::class, 'magicName');
            expect((string) $magicName)->toBe('non-empty-string');

            $magicTags = DocblockParser::parseProperty(MagicPropertyFixture::class, 'magicTags');
            expect((string) $magicTags)->toBe('list<int>');
        });

        test('inherits magic @property docblocks across inheritance hierarchy', function () {
            $inheritedRole = DocblockParser::parseProperty(ChildMagicPropertyFixture::class, 'magicRole');

            expect($inheritedRole)->not()->toBeNull()
                ->and((string) $inheritedRole)->toContain('admin')
            ;
        });

        test('returns null for un-annotated properties or non-existent classes', function () {
            expect(DocblockParser::parseProperty('NonExistentClass123', 'prop'))->toBeNull();
            expect(DocblockParser::parseProperty(ConfiguredProperty::class, 'nonExistentProperty'))->toBeNull();
        });

        test('returns null for properties marked with @typephp-ignore', function () {
            $ignored = DocblockParser::parseProperty(IgnoredMethod::class, 'ignoredProperty');

            expect($ignored)->toBeNull();
        });
    });

    describe('Magic Method Parsing (parseMagicMethod)', function () {
        test('parses dynamic @method annotations with variadics and optional parameters', function () {
            $method = DocblockParser::parseMagicMethod(MagicMethodFixture::class, 'processId');

            expect($method)->not()->toBeNull()
                ->and((string) $method['return'])->toBe('positive-int')
                ->and($method['parameters'])->toHaveCount(2)
                ->and($method['parameters'][0]['name'])->toBe('id')
                ->and((string) $method['parameters'][0]['type'])->toBe('positive-int')
            ;

            $variadicMethod = DocblockParser::parseMagicMethod(MagicMethodFixture::class, 'fetchList');
            expect($variadicMethod['parameters'][0]['isVariadic'])->toBeTrue();
        });

        test('inherits magic @method annotations from parent classes, interfaces, and traits', function () {
            $parentMethod = DocblockParser::parseMagicMethod(ChildMagicMethodService::class, 'parentMethod');
            expect($parentMethod)->not()->toBeNull();

            $interfaceMethod = DocblockParser::parseMagicMethod(ChildMagicMethodService::class, 'interfaceMethod');
            expect($interfaceMethod)->not()->toBeNull();

            $traitMethod = DocblockParser::parseMagicMethod(ChildMagicMethodService::class, 'traitMethod');
            expect($traitMethod)->not()->toBeNull();
        });

        test('returns null for non-existent magic methods or non-existent classes', function () {
            expect(DocblockParser::parseMagicMethod('NonExistentClass123', 'method'))->toBeNull();
            expect(DocblockParser::parseMagicMethod(MagicMethodFixture::class, 'nonExistentMagicMethod'))->toBeNull();
        });
    });

    describe('Class Aliases (parseClassAliases)', function () {
        test('parses and returns all local type aliases for a class', function () {
            $aliases = DocblockParser::parseClassAliases(NestedAliasService::class);

            expect($aliases)->toHaveKey('LocalId')
                ->and($aliases)->toHaveKey('LocalStatus')
                ->and($aliases)->toHaveKey('LocalRecordShape')
                ->and((string) $aliases['LocalId'])->toBe('positive-int')
            ;
        });

        test('returns empty array for non-existent classes', function () {
            expect(DocblockParser::parseClassAliases('NonExistentClass123'))->toBe([]);
        });
    });

    describe('AST Type Alias Substitution (substituteAliases)', function () {
        beforeEach(function () {
            $this->aliases = [
                'UserId' => new IdentifierTypeNode('positive-int'),
                'UserName' => new IdentifierTypeNode('non-empty-string'),
                'UserRole' => new IdentifierTypeNode("'admin'|'user'"),
            ];
        });

        test('substitutes aliases in IdentifierTypeNode', function () {
            $node = new IdentifierTypeNode('UserId');
            $result = DocblockParser::substituteAliases($node, $this->aliases);

            expect((string) $result)->toBe('positive-int');

            $unaliased = new IdentifierTypeNode('string');
            expect(DocblockParser::substituteAliases($unaliased, $this->aliases))->toBe($unaliased);
        });

        test('substitutes parameter and return aliases in CallableTypeNode', function () {
            $callableNode = new CallableTypeNode(
                new IdentifierTypeNode('callable'),
                [new CallableTypeParameterNode(new IdentifierTypeNode('UserId'), false, false, 'id', false)],
                new IdentifierTypeNode('UserName'),
                []
            );

            $result = DocblockParser::substituteAliases($callableNode, $this->aliases);

            expect($result)->toBeInstanceOf(CallableTypeNode::class)
                ->and((string) $result)->toContain('positive-int')
                ->and((string) $result)->toContain('non-empty-string')
            ;
        });

        test('substitutes target and offset aliases in OffsetAccessTypeNode', function () {
            $offsetNode = new OffsetAccessTypeNode(new IdentifierTypeNode('UserId'), new IdentifierTypeNode('UserName'));
            $result = DocblockParser::substituteAliases($offsetNode, $this->aliases);

            expect($result)->toBeInstanceOf(OffsetAccessTypeNode::class)
                ->and((string) $result->type)->toBe('positive-int')
                ->and((string) $result->offset)->toBe('non-empty-string')
            ;
        });

        test('substitutes inner type aliases in ArrayTypeNode (UserId[] -> positive-int[])', function () {
            $arrNode = new ArrayTypeNode(new IdentifierTypeNode('UserId'));
            $result = DocblockParser::substituteAliases($arrNode, $this->aliases);

            expect($result)->toBeInstanceOf(ArrayTypeNode::class)
                ->and((string) $result)->toBe('positive-int[]')
            ;
        });

        test('substitutes base and generic argument aliases in GenericTypeNode (Collection<UserId>)', function () {
            $genericNode = new GenericTypeNode(new IdentifierTypeNode('Collection'), [new IdentifierTypeNode('UserId')]);
            $result = DocblockParser::substituteAliases($genericNode, $this->aliases);

            expect($result)->toBeInstanceOf(GenericTypeNode::class)
                ->and((string) $result)->toContain('positive-int')
            ;
        });

        test('substitutes inner type aliases in NullableTypeNode (?UserId -> ?positive-int)', function () {
            $nullableNode = new NullableTypeNode(new IdentifierTypeNode('UserId'));
            $result = DocblockParser::substituteAliases($nullableNode, $this->aliases);

            expect($result)->toBeInstanceOf(NullableTypeNode::class)
                ->and((string) $result)->toBe('?positive-int')
            ;
        });

        test('substitutes member type aliases in UnionTypeNode (UserId|UserName)', function () {
            $unionNode = new UnionTypeNode([new IdentifierTypeNode('UserId'), new IdentifierTypeNode('UserName')]);
            $result = DocblockParser::substituteAliases($unionNode, $this->aliases);

            expect($result)->toBeInstanceOf(UnionTypeNode::class)
                ->and((string) $result)->toContain('positive-int')
                ->and((string) $result)->toContain('non-empty-string')
            ;
        });

        test('substitutes member type aliases in IntersectionTypeNode (UserId&UserName)', function () {
            $intersectionNode = new IntersectionTypeNode([new IdentifierTypeNode('UserId'), new IdentifierTypeNode('UserName')]);
            $result = DocblockParser::substituteAliases($intersectionNode, $this->aliases);

            expect($result)->toBeInstanceOf(IntersectionTypeNode::class)
                ->and((string) $result)->toContain('positive-int')
                ->and((string) $result)->toContain('non-empty-string')
            ;
        });

        test('substitutes field and unsealed type aliases in ArrayShapeNode', function () {
            $unsealed = new ArrayShapeUnsealedTypeNode(new IdentifierTypeNode('UserName'), new IdentifierTypeNode('UserId'));
            $shapeNode = ArrayShapeNode::createUnsealed([
                new ArrayShapeItemNode(new ConstExprStringNode('id', ConstExprStringNode::SINGLE_QUOTED), false, new IdentifierTypeNode('UserId')),
            ], $unsealed);

            $result = DocblockParser::substituteAliases($shapeNode, $this->aliases);

            expect($result)->toBeInstanceOf(ArrayShapeNode::class)
                ->and((string) $result->items[0]->valueType)->toBe('positive-int')
                ->and((string) $result->unsealedType?->keyType)->toBe('positive-int')
                ->and((string) $result->unsealedType?->valueType)->toBe('non-empty-string')
            ;
        });

        test('substitutes property value aliases in ObjectShapeNode', function () {
            $objShapeNode = new ObjectShapeNode([
                new ObjectShapeItemNode(new IdentifierTypeNode('id'), false, new IdentifierTypeNode('UserId')),
                new ObjectShapeItemNode(new IdentifierTypeNode('name'), false, new IdentifierTypeNode('UserName')),
            ]);

            $result = DocblockParser::substituteAliases($objShapeNode, $this->aliases);

            expect($result)->toBeInstanceOf(ObjectShapeNode::class)
                ->and((string) $result->items[0]->valueType)->toBe('positive-int')
                ->and((string) $result->items[1]->valueType)->toBe('non-empty-string')
            ;
        });
    });

    describe('Generic Type Aliases (substituteAliases)', function () {
        test('expands parameterized alias with all arguments and sequential defaults (Pair<TFirst, TSecond = TFirst>)', function () {
            $doc = '/** @phpstan-type Pair<TFirst, TSecond = TFirst> array{TFirst, TSecond} */';
            $phpDocNode = DocblockExtractor::parseDocString($doc);
            $aliases = [];
            DocblockExtractor::extractAliases($phpDocNode, $aliases, new ReflectionClass(UserService::class));

            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();

            $twoArgs = $typeParser->parse(new TokenIterator($lexer->tokenize('Pair<int, string>')));
            expect((string) DocblockParser::substituteAliases($twoArgs, $aliases))
                ->toBe('array{int, string}')
            ;

            $oneArg = $typeParser->parse(new TokenIterator($lexer->tokenize('Pair<positive-int>')));
            expect((string) DocblockParser::substituteAliases($oneArg, $aliases))
                ->toBe('array{positive-int, positive-int}')
            ;

            $nested = $typeParser->parse(new TokenIterator($lexer->tokenize('Pair<int, Pair<string, bool>>')));
            expect((string) DocblockParser::substituteAliases($nested, $aliases))
                ->toBe('array{int, array{string, bool}}')
            ;
        });

        test('expands recursive generic alias (Tree<T>) and binds cyclic placeholder', function () {
            $doc = '/** @phpstan-type Tree<T> array{value: T, children: list<Tree<T>>} */';
            $phpDocNode = DocblockExtractor::parseDocString($doc);
            $aliases = [];
            DocblockExtractor::extractAliases($phpDocNode, $aliases, new ReflectionClass(UserService::class));

            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $treeInt = $typeParser->parse(new TokenIterator($lexer->tokenize('Tree<positive-int>')));
            $expanded = DocblockParser::substituteAliases($treeInt, $aliases);

            expect($expanded)->toBeInstanceOf(ArrayShapeNode::class);
            $childrenGeneric = $expanded->items[1]->valueType;
            expect($childrenGeneric)->toBeInstanceOf(GenericTypeNode::class);
            $placeholder = $childrenGeneric->genericTypes[0];
            expect($placeholder->getAttribute('typephp_recursive_alias'))->toBe($expanded);
        });

        test('prevents infinite expansion on non-regular polymorphic recursion', function () {
            $doc = '/** @phpstan-type Bad<T> array{x: Bad<list<T>>} */';
            $phpDocNode = DocblockExtractor::parseDocString($doc);
            $aliases = [];
            DocblockExtractor::extractAliases($phpDocNode, $aliases, new ReflectionClass(UserService::class));

            [$typeParser, $lexer] = DocblockExtractor::getTypeParserComponents();
            $node = $typeParser->parse(new TokenIterator($lexer->tokenize('Bad<int>')));
            $expanded = DocblockParser::substituteAliases($node, $aliases);

            expect($expanded)->toBeInstanceOf(ArrayShapeNode::class);
        });
    });

    describe('Function & Method Scoped Type Aliases and Shadowing', function () {
        test('method-level @phpstan-type and @phpstan-import-type shadow class-level and parent-method aliases', function () {
            $methodContract = DocblockParser::parse(TypePHPTestParserMethodShadowFixture::class . '::check');
            $siblingContract = DocblockParser::parse(TypePHPTestParserMethodShadowFixture::class . '::sibling');

            expect((string) $methodContract['types']['status'])->toBe("'child_method'")
                ->and((string) $methodContract['return'])->toBe("'child_method'")
                ->and((string) $methodContract['types']['label'])->toBe('positive-int')
                ->and((string) $methodContract['aliases']['SharedStatus'])->toBe("'child_method'")
                ->and((string) $methodContract['aliases']['SharedLabel'])->toBe('positive-int')
                ->and((string) $siblingContract['types']['status'])->toBe("'class_level'")
                ->and((string) $siblingContract['aliases']['SharedStatus'])->toBe("'class_level'")
            ;
        });

        test('resolves function-level aliases inside @template bounds/defaults and from function imports', function () {
            $sourceContract = DocblockParser::parse('typephpTestParserAliasSourceFunc');
            $consumerContract = DocblockParser::parse('typephpTestParserAliasConsumerFunc');

            expect($sourceContract['templates'])->toHaveKey('T')
                ->and((string) $sourceContract['templates']['T']->bound)->toBe('array{id: positive-int}')
                ->and((string) $sourceContract['templates']['T']->default)->toBe('array{id: positive-int}')
                ->and((string) $consumerContract['types']['box'])->toBe('array{id: positive-int}')
                ->and((string) $consumerContract['return'])->toBe('array{id: positive-int}')
            ;
        });

        test('anonymous classes inside a function inherit enclosing function aliases and can shadow them', function () {
            [$inheriting, $shadowing] = typephpTestParserAnonClassFactory();

            $inheritingContract = DocblockParser::parse($inheriting::class . '::accept');
            $shadowingContract = DocblockParser::parse($shadowing::class . '::accept');

            expect((string) $inheritingContract['types']['id'])->toBe('positive-int')
                ->and((string) $shadowingContract['types']['label'])->toBe('non-empty-string')
            ;
        });
    });
});
