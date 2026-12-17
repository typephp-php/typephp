<?php

declare(strict_types=1);

namespace TypePHP\Internal\Docblock;

use PHPStan\PhpDocParser\Ast\PhpDoc\GenericTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\MethodTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ParamOutTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ParamTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\PhpDocNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\ReturnTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\SelfOutTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasImportTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\TypeAliasTagValueNode;
use PHPStan\PhpDocParser\Ast\PhpDoc\VarTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\GenericTypeNode;
use PHPStan\PhpDocParser\Ast\Type\IdentifierTypeNode;
use PHPStan\PhpDocParser\Ast\Type\InvalidTypeNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;
use PHPStan\PhpDocParser\Lexer\Lexer;
use PHPStan\PhpDocParser\Parser\ConstExprParser;
use PHPStan\PhpDocParser\Parser\PhpDocParser;
use PHPStan\PhpDocParser\Parser\TokenIterator;
use PHPStan\PhpDocParser\Parser\TypeParser;
use PHPStan\PhpDocParser\ParserConfig;
use TypePHP\Internal\Ast\ContractVisitor;
use TypePHP\Internal\Diagnostic\DebugLog;
use TypePHP\Internal\Resolver\HierarchyResolver;
use TypePHP\Internal\Resolver\SpecialTypeResolver;
use TypePHP\Internal\Util\ClassNameValidator;
use TypePHP\Internal\Util\StubManager;

/**
 * @internal Encapsulates PHPDoc AST parsing, tokenizing, and tag extractions.
 */
final class DocblockExtractor
{
    /**
     * In-memory cache for normalized and parsed PhpDocNode ASTs keyed by raw docblock string.
     *
     * @var array<string, PhpDocNode>
     */
    private static array $docParseCache = [];

    private static ?PhpDocParser $phpDocParser = null;

    private static ?TypeParser $typeParser = null;

    private static ?Lexer $lexer = null;

    private const TEMPLATE_TAG_PRIORITIES = [
        '@template' => 1,
        '@template-covariant' => 1,
        '@template-contravariant' => 1,
        '@psalm-template' => 2,
        '@psalm-template-covariant' => 2,
        '@psalm-template-contravariant' => 2,
        '@phpstan-template' => 3,
        '@phpstan-template-covariant' => 3,
        '@phpstan-template-contravariant' => 3,
    ];

    /**
     * Resets the parsed docblock cache. Useful for test isolation.
     */
    public static function reset(): void
    {
        self::$docParseCache = [];
    }

    /**
     * Returns shared static instances of PHPStan's PhpDocParser and Lexer.
     *
     * @return array{PhpDocParser, Lexer}
     */
    public static function getParserComponents(): array
    {
        self::initParserComponents();

        /** @var PhpDocParser $docParser */
        $docParser = self::$phpDocParser;
        /** @var Lexer $lexer */
        $lexer = self::$lexer;

        return [$docParser, $lexer];
    }

    /**
     * Returns shared static instances of PHPStan's TypeParser and Lexer.
     *
     * @return array{TypeParser, Lexer}
     */
    public static function getTypeParserComponents(): array
    {
        self::initParserComponents();

        /** @var TypeParser $typeParser */
        $typeParser = self::$typeParser;
        /** @var Lexer $lexer */
        $lexer = self::$lexer;

        return [$typeParser, $lexer];
    }

    private static function initParserComponents(): void
    {
        if (self::$phpDocParser === null || self::$typeParser === null || self::$lexer === null) {
            $config = new ParserConfig(usedAttributes: []);
            self::$lexer = new Lexer($config);
            $constExprParser = new ConstExprParser($config);
            self::$typeParser = new TypeParser($config, $constExprParser);
            self::$phpDocParser = new PhpDocParser($config, self::$typeParser, $constExprParser);
        }
    }

    /**
     * Extracts magic property contract permissions (read, write) and types from class docblocks.
     *
     * @return array{readable: bool, writable: bool, readType: ?TypeNode, writeType: ?TypeNode}|null
     */
    public static function extractMagicPropertyContract(string $doc, string $propName): ?array
    {
        try {
            $phpDocNode = self::parseDocString($doc);

            $propTag = null;
            foreach ($phpDocNode->getPropertyTagValues() as $tag) {
                if (ltrim($tag->propertyName, '$') === $propName) {
                    $propTag = $tag;

                    break;
                }
            }

            $readTag = null;
            foreach ($phpDocNode->getPropertyReadTagValues() as $tag) {
                if (ltrim($tag->propertyName, '$') === $propName) {
                    $readTag = $tag;

                    break;
                }
            }

            $writeTag = null;
            foreach ($phpDocNode->getPropertyWriteTagValues() as $tag) {
                if (ltrim($tag->propertyName, '$') === $propName) {
                    $writeTag = $tag;

                    break;
                }
            }

            if ($propTag === null && $readTag === null && $writeTag === null) {
                return null;
            }

            $readType = null;
            if ($readTag !== null) {
                $readType = $readTag->type;
            } elseif ($propTag !== null) {
                $readType = $propTag->type;
            }

            $writeType = null;
            if ($writeTag !== null) {
                $writeType = $writeTag->type;
            } elseif ($propTag !== null) {
                $writeType = $propTag->type;
            }

            return [
                'readable' => $readType !== null,
                'writable' => $writeType !== null,
                'readType' => $readType,
                'writeType' => $writeType,
            ];
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return null;
        }
    }

    /**
     * Normalizes and parses a PHPDoc doccomment string into an AST PhpDocNode with in-memory memoization.
     */
    public static function parseDocString(string $doc): PhpDocNode
    {
        if (isset(self::$docParseCache[$doc])) {
            return self::$docParseCache[$doc];
        }

        $normalized = DocblockNormalizer::normalize($doc);
        [$phpDocParser, $lexer] = self::getParserComponents();
        $tokens = new TokenIterator($lexer->tokenize($normalized));

        return self::$docParseCache[$doc] = $phpDocParser->parse($tokens);
    }

    /**
     * Extracts parameter tags with priority: @phpstan-param > @psalm-param > @param.
     *
     * @return array<string, ParamTagValueNode>
     */
    public static function getParamTags(PhpDocNode $node): array
    {
        $tags = [];

        foreach ($node->getParamTagValues('@param') as $tag) {
            $pName = ltrim($tag->parameterName, '$');
            $tags[$pName] = $tag;
        }

        foreach ($node->getParamTagValues('@psalm-param') as $tag) {
            $pName = ltrim($tag->parameterName, '$');
            $tags[$pName] = $tag;
        }

        foreach ($node->getParamTagValues('@phpstan-param') as $tag) {
            $pName = ltrim($tag->parameterName, '$');
            $tags[$pName] = $tag;
        }

        return $tags;
    }

    /**
     * Extracts parameter-out tags with priority: @phpstan-param-out > @psalm-param-out > @param-out.
     *
     * @return array<string, ParamOutTagValueNode>
     */
    public static function getParamOutTags(PhpDocNode $node): array
    {
        $tags = [];

        foreach ($node->getTagsByName('@param-out') as $tag) {
            if ($tag->value instanceof ParamOutTagValueNode) {
                $pName = ltrim($tag->value->parameterName, '$');
                $tags[$pName] = $tag->value;
            }
        }

        foreach ($node->getTagsByName('@psalm-param-out') as $tag) {
            if ($tag->value instanceof ParamOutTagValueNode) {
                $pName = ltrim($tag->value->parameterName, '$');
                $tags[$pName] = $tag->value;
            }
        }

        foreach ($node->getTagsByName('@phpstan-param-out') as $tag) {
            if ($tag->value instanceof ParamOutTagValueNode) {
                $pName = ltrim($tag->value->parameterName, '$');
                $tags[$pName] = $tag->value;
            }
        }

        return $tags;
    }

    /**
     * Extracts self-out / this-out tags with priority: @phpstan-* > @psalm-* > standard.
     */
    public static function getSelfOutTag(PhpDocNode $node): ?TypeNode
    {
        $phpstanTags = [
            ...$node->getTagsByName('@phpstan-self-out'),
            ...$node->getTagsByName('@phpstan-this-out'),
        ];
        foreach ($phpstanTags as $tag) {
            if ($tag->value instanceof SelfOutTagValueNode) {
                return $tag->value->type;
            }
        }

        $psalmTags = [
            ...$node->getTagsByName('@psalm-self-out'),
            ...$node->getTagsByName('@psalm-this-out'),
        ];
        foreach ($psalmTags as $tag) {
            if ($tag->value instanceof SelfOutTagValueNode) {
                return $tag->value->type;
            }
        }

        $standardTags = [
            ...$node->getTagsByName('@self-out'),
            ...$node->getTagsByName('@this-out'),
        ];
        foreach ($standardTags as $tag) {
            if ($tag->value instanceof SelfOutTagValueNode) {
                return $tag->value->type;
            }
            if ($tag->value instanceof GenericTagValueNode) {
                try {
                    [$typeParser, $lexer] = self::getTypeParserComponents();
                    $tokens = new TokenIterator($lexer->tokenize($tag->value->value));

                    return $typeParser->parse($tokens);
                } catch (\Throwable $e) {
                    DebugLog::swallowed($e); // @codeCoverageIgnore
                    // Silently ignore malformed tags
                }
            }
        }

        return null;
    }

    /**
     * Extracts return tag with priority: @phpstan-return > @psalm-return > @return.
     */
    public static function getReturnTag(PhpDocNode $node): ?ReturnTagValueNode
    {
        $phpstanReturns = $node->getReturnTagValues('@phpstan-return');
        if (\count($phpstanReturns) > 0) {
            return $phpstanReturns[0];
        }

        $psalmReturns = $node->getReturnTagValues('@psalm-return');
        if (\count($psalmReturns) > 0) {
            return $psalmReturns[0];
        }

        $returns = $node->getReturnTagValues('@return');
        if (\count($returns) > 0) {
            return $returns[0];
        }

        return null;
    }

    /**
     * Extracts @var tags with priority per variable name: @phpstan-var > @psalm-var > @var.
     *
     * @return array<VarTagValueNode>
     */
    public static function getVarTags(PhpDocNode $node): array
    {
        $named = [];

        foreach ($node->getVarTagValues('@var') as $tag) {
            $vName = ltrim($tag->variableName, '$');
            if ($vName !== '') {
                $named[$vName] = $tag;
            }
        }

        foreach ($node->getVarTagValues('@psalm-var') as $tag) {
            $vName = ltrim($tag->variableName, '$');
            if ($vName !== '') {
                $named[$vName] = $tag;
            }
        }

        foreach ($node->getVarTagValues('@phpstan-var') as $tag) {
            $vName = ltrim($tag->variableName, '$');
            if ($vName !== '') {
                $named[$vName] = $tag;
            }
        }

        $unnamed = [];
        $unnamedPhpstan = array_values(array_filter($node->getVarTagValues('@phpstan-var'), fn ($t) => $t->variableName === ''));
        $unnamedPsalm = array_values(array_filter($node->getVarTagValues('@psalm-var'), fn ($t) => $t->variableName === ''));
        $unnamedStandard = array_values(array_filter($node->getVarTagValues('@var'), fn ($t) => $t->variableName === ''));

        if (\count($unnamedPhpstan) > 0) {
            $unnamed = $unnamedPhpstan;
        } elseif (\count($unnamedPsalm) > 0) {
            $unnamed = $unnamedPsalm;
        } elseif (\count($unnamedStandard) > 0) {
            $unnamed = $unnamedStandard;
        }

        return array_values([...$named, ...$unnamed]);
    }

    /**
     * Extracts all @template tags in declaration order with priority: @phpstan-template-* > @psalm-template-* > @template-*.
     * Merges bounds and defaults when variance and bounds are split across multiple tags for the same template.
     *
     * @return array<string, TemplateTagValueNode>
     */
    public static function extractTemplates(PhpDocNode $node): array
    {
        $templates = [];
        $priorities = [];

        foreach ($node->getTags() as $tagNode) {
            $priority = self::TEMPLATE_TAG_PRIORITIES[$tagNode->name] ?? null;
            if ($priority === null || ! ($tagNode->value instanceof TemplateTagValueNode)) {
                continue;
            }

            $newTag = $tagNode->value;
            $tName = $newTag->name;

            if (! isset($templates[$tName])) {
                $templates[$tName] = $newTag;
                $priorities[$tName] = $priority;

                continue;
            }

            $existingTag = $templates[$tName];
            $existingPriority = $priorities[$tName];

            if ($priority >= $existingPriority) {
                $templates[$tName] = new TemplateTagValueNode(
                    $tName,
                    $newTag->bound ?? $existingTag->bound,
                    $newTag->description !== '' ? $newTag->description : $existingTag->description,
                    $newTag->default ?? $existingTag->default
                );
                $priorities[$tName] = $priority;
            } else {
                $templates[$tName] = new TemplateTagValueNode(
                    $tName,
                    $existingTag->bound ?? $newTag->bound,
                    $existingTag->description !== '' ? $existingTag->description : $newTag->description,
                    $existingTag->default ?? $newTag->default
                );
            }
        }

        return $templates;
    }

    /**
     * Extracts declared template variances ('covariant', 'contravariant', or 'invariant') per template name in declaration order.
     *
     * @return array<string, string>
     */
    public static function extractTemplateVariances(PhpDocNode $node): array
    {
        $variances = [];
        $priorities = [];

        foreach ($node->getTags() as $tagNode) {
            $priority = self::TEMPLATE_TAG_PRIORITIES[$tagNode->name] ?? null;
            if ($priority === null || ! ($tagNode->value instanceof TemplateTagValueNode)) {
                continue;
            }

            $tName = $tagNode->value->name;
            $lowerTag = strtolower($tagNode->name);

            $variance = match (true) {
                str_contains($lowerTag, 'covariant') => 'covariant',
                str_contains($lowerTag, 'contravariant') => 'contravariant',
                default => 'invariant',
            };

            if (! isset($priorities[$tName])) {
                $variances[$tName] = $variance;
                $priorities[$tName] = $priority;
            } elseif ($priority >= $priorities[$tName]) {
                if ($variance !== 'invariant' || $variances[$tName] === 'invariant') {
                    $variances[$tName] = $variance;
                }
                $priorities[$tName] = $priority;
            }
        }

        return $variances;
    }

    /**
     * Extracts all inherited template type tags (@extends, @implements, @use and their @template-*, @phpstan-*, @psalm-* variants).
     *
     * @return array<int, \PHPStan\PhpDocParser\Ast\PhpDoc\ExtendsTagValueNode|\PHPStan\PhpDocParser\Ast\PhpDoc\ImplementsTagValueNode|\PHPStan\PhpDocParser\Ast\PhpDoc\UsesTagValueNode>
     */
    public static function getInheritedTags(PhpDocNode $node): array
    {
        $tags = [];
        $tagNames = [
            '@extends',
            '@template-extends',
            '@phpstan-extends',
            '@psalm-extends',
            '@implements',
            '@template-implements',
            '@phpstan-implements',
            '@psalm-implements',
            '@use',
            '@template-use',
            '@phpstan-use',
        ];

        foreach ($tagNames as $name) {
            foreach ($node->getTagsByName($name) as $tagNode) {
                if (
                    $tagNode->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\ExtendsTagValueNode ||
                    $tagNode->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\ImplementsTagValueNode ||
                    $tagNode->value instanceof \PHPStan\PhpDocParser\Ast\PhpDoc\UsesTagValueNode
                ) {
                    $tags[] = $tagNode->value;
                }
            }
        }

        return $tags;
    }

    /**
     * Extracts a TypeNode from a property's @var, @param, @phpstan-param, or @psalm-param docblock.
     */
    public static function extractTypeFromPropertyDoc(string $doc, string $propName): ?TypeNode
    {
        try {
            $phpDocNode = self::parseDocString($doc);

            foreach (self::getVarTags($phpDocNode) as $varTag) {
                $tagVarName = ltrim($varTag->variableName, '$');
                if ($tagVarName === '' || $tagVarName === $propName) {
                    return $varTag->type;
                }
            }

            foreach (self::getParamTags($phpDocNode) as $tagParamName => $paramTag) {
                if ($tagParamName === '' || $tagParamName === $propName) {
                    return $paramTag->type;
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore malformed property docblocks
        }

        return null;
    }

    /**
     * Extracts the first @var tag's type string and variable name from a docblock string.
     *
     * @return array{0: string, 1: string}|null
     */
    public static function extractVarTagFromDoc(string $doc): ?array
    {
        try {
            $phpDocNode = self::parseDocString($doc);
            $varTags = self::getVarTags($phpDocNode);
            if (\count($varTags) > 0) {
                $typeString = (string) $varTags[0]->type;
                $varName = ltrim($varTags[0]->variableName, '$');

                return [$typeString, $varName];
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore malformed docblocks
        }

        return null;
    }

    /**
     * Extracts the `@template-bind` tag value with priority:
     * `@phpstan-template-bind` > `@psalm-template-bind` > `@template-bind`.
     */
    public static function getTemplateBindTag(PhpDocNode $node): ?GenericTagValueNode
    {
        foreach (['@phpstan-template-bind', '@psalm-template-bind', '@template-bind'] as $tagName) {
            foreach ($node->getTagsByName($tagName) as $tag) {
                if ($tag->value instanceof GenericTagValueNode) {
                    return $tag->value;
                }
            }
        }

        return null;
    }

    /**
     * Extracts and validates the single-line type argument list from a docblock's `@template-bind <...>` tag,
     * preserving `*` wildcards and ignoring trailing descriptions.
     */
    public static function extractTemplateBindFromDoc(string $doc): ?string
    {
        if (! str_contains($doc, 'template-bind')) {
            return null;
        }

        try {
            $normalizedDoc = preg_replace('/^\/\*\*(?=\S)/', '/** ', ltrim($doc)) ?? $doc;
            $normalizedDoc = preg_replace('/(?<=\S)\*\/$/', ' */', rtrim($normalizedDoc)) ?? $normalizedDoc;
            $phpDocNode = self::parseDocString($normalizedDoc);
            $tagValue = self::getTemplateBindTag($phpDocNode);
            if ($tagValue === null) {
                return null;
            }

            $inner = self::extractAngleBracketContent($tagValue->value);
            if ($inner === null) {
                return null;
            }

            $parsed = self::parseTemplateBindArgs($inner);
            if ($parsed === []) {
                return null;
            }

            $parts = [];
            foreach ($parsed as $typeNode) {
                $parts[] = $typeNode === null
                    ? '*'
                    : (preg_replace('/[\r\n]+/', ' ', (string) $typeNode) ?? (string) $typeNode);
            }

            return implode(', ', $parts);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return null;
        }
    }

    /**
     * Parses a comma-separated `@template-bind` type argument list into TypeNodes,
     * representing `*` wildcards as `null` via `GenericTypeNode::VARIANCE_BIVARIANT`.
     *
     * @return list<?TypeNode>
     */
    public static function parseTemplateBindArgs(string $typeArgsString): array
    {
        $normalized = DocblockNormalizer::normalize('__TypePHPTemplateBind<' . $typeArgsString . '>');
        [$typeParser, $lexer] = self::getTypeParserComponents();
        $tokens = new TokenIterator($lexer->tokenize($normalized));
        $parsed = $typeParser->parse($tokens);

        if (! ($parsed instanceof GenericTypeNode)) {
            return [];
        }

        $args = [];
        foreach ($parsed->genericTypes as $idx => $typeNode) {
            $variance = $parsed->variances[$idx] ?? GenericTypeNode::VARIANCE_INVARIANT;
            if (
                $variance === GenericTypeNode::VARIANCE_BIVARIANT
                || ($typeNode instanceof IdentifierTypeNode && $typeNode->name === '*')
            ) {
                $args[] = null;
            } else {
                $args[] = $typeNode;
            }
        }

        return $args;
    }

    /**
     * Extracts the balanced content inside leading `<...>` from a GenericTagValueNode value,
     * stripping any trailing description text after the closing `>`.
     */
    private static function extractAngleBracketContent(string $value): ?string
    {
        $trimmed = ltrim($value);
        if ($trimmed === '' || $trimmed[0] !== '<') {
            return null;
        }

        $len = \strlen($trimmed);
        $depth = 0;
        $inQuote = null;

        for ($i = 0; $i < $len; $i++) {
            $ch = $trimmed[$i];

            if ($inQuote !== null) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;

                    continue;
                }
                if ($ch === $inQuote) {
                    $inQuote = null;
                }

                continue;
            }

            if ($ch === '\'' || $ch === '"') {
                $inQuote = $ch;

                continue;
            }

            if ($ch === '<') {
                if ($i + 1 < $len && $trimmed[$i + 1] === '=') {
                    $i++;

                    continue;
                }
                $depth++;
            } elseif ($ch === '>') {
                $prev = $i > 0 ? $trimmed[$i - 1] : '';
                if ($prev === '=' || $prev === '-') {
                    continue;
                }
                $depth--;
                if ($depth === 0) {
                    $inner = substr($trimmed, 1, $i - 1);
                    $inner = preg_replace('/\r?\n[ \t]*\*(?!\/)[ \t]?/', ' ', $inner) ?? $inner;
                    $inner = trim($inner);

                    return $inner !== '' ? $inner : null;
                }
            }
        }

        return null;
    }

    /**
     * Extracts local and imported type aliases (@phpstan-type/@psalm-type and @phpstan-import-type/@psalm-import-type) from a PHPDoc node.
     * Supports both plain aliases (TypeNode) and generic aliases (GenericTypeAlias).
     * Prioritizes @phpstan-* > @psalm-* within the same docblock, and child class overrides over parent classes across inheritance.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     * @param array<string, true> $ignoredTemplates
     * @param bool $overrideExisting
     */
    public static function extractAliases(
        PhpDocNode $phpDocNode,
        array &$aliases,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref,
        array $ignoredTemplates = [],
        bool $overrideExisting = false
    ): void {
        self::extractAliasesInternal($phpDocNode, $aliases, $ref, $ignoredTemplates, [], $overrideExisting);
    }

    /**
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     * @param array<string, true> $ignoredTemplates
     * @param array<string, true> $visitedImports
     * @param bool $overrideExisting
     */
    private static function extractAliasesInternal(
        PhpDocNode $phpDocNode,
        array &$aliases,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref,
        array $ignoredTemplates,
        array $visitedImports,
        bool $overrideExisting = false
    ): void {
        /** @var array<string, TypeNode|GenericTypeAlias> $currentDocAliases */
        $currentDocAliases = [];

        foreach ($phpDocNode->getTagsByName('@psalm-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode && ! ($tag->value->type instanceof InvalidTypeNode)) {
                $currentDocAliases[$tag->value->alias] = self::buildAliasEntry($tag->value);
            }
        }

        foreach ($phpDocNode->getTagsByName('@phpstan-type') as $tag) {
            if ($tag->value instanceof TypeAliasTagValueNode && ! ($tag->value->type instanceof InvalidTypeNode)) {
                $currentDocAliases[$tag->value->alias] = self::buildAliasEntry($tag->value);
            }
        }

        /** @var array<string, TypeNode|GenericTypeAlias> $currentDocImports */
        $currentDocImports = [];
        $importTags = [
            ...$phpDocNode->getTagsByName('@psalm-import-type'),
            ...$phpDocNode->getTagsByName('@phpstan-import-type'),
        ];

        foreach ($importTags as $tag) {
            if ($tag->value instanceof TypeAliasImportTagValueNode) {
                $importTag = $tag->value;
                $localName = $importTag->importedAs ?? $importTag->importedAlias;

                if (($overrideExisting || ! isset($aliases[$localName])) && ! isset($currentDocAliases[$localName])) {
                    $resolvedType = self::resolveImportTagSource($importTag, $ref, $visitedImports);
                    if ($resolvedType !== null) {
                        $currentDocImports[$localName] = $resolvedType;
                    }
                }
            }
        }

        /** @var array<string, true> $allAliasNames */
        $allAliasNames = [];
        foreach (array_keys($aliases) as $k) {
            $allAliasNames[$k] = true;
        }
        foreach (array_keys($currentDocImports) as $k) {
            $allAliasNames[$k] = true;
        }
        foreach (array_keys($currentDocAliases) as $k) {
            $allAliasNames[$k] = true;
        }

        /** @var array<string, TypeNode> $plainScopeAliases */
        $plainScopeAliases = [];
        foreach ([...$aliases, ...$currentDocImports, ...$currentDocAliases] as $k => $v) {
            if ($v instanceof TypeNode) {
                $plainScopeAliases[$k] = $v;
            }
        }

        // Pass 1: Resolve generic alias definitions (expanding plain aliases in bounds/defaults/body while preserving generic references)
        foreach ($currentDocAliases as $name => $entry) {
            if (! ($entry instanceof GenericTypeAlias)) {
                continue;
            }

            /** @var array<string, true> $localTemplateNames */
            $localTemplateNames = [];
            foreach ($entry->templateTypes as $tTag) {
                $localTemplateNames[$tTag->name] = true;
            }

            $ignoredForBody = [...$ignoredTemplates, ...$allAliasNames, ...$localTemplateNames];
            $scopedPlain = array_diff_key($plainScopeAliases, $localTemplateNames);

            $resolvedTemplateTypes = [];
            /** @var array<string, true> $declaredSoFar */
            $declaredSoFar = [];
            foreach ($entry->templateTypes as $tTag) {
                $ignoredForParam = [...$ignoredTemplates, ...$allAliasNames, ...$declaredSoFar, $tTag->name => true];
                $paramPlainScope = array_diff_key($plainScopeAliases, $declaredSoFar, [$tTag->name => true]);

                $bound = $tTag->bound;
                if ($bound !== null) {
                    if ($paramPlainScope !== []) {
                        $bound = DocblockParser::substituteAliases($bound, $paramPlainScope, [], $ref);
                    }
                    $bound = SpecialTypeResolver::resolve($bound, $ref, null, $ignoredForParam);
                }

                $default = $tTag->default;
                if ($default !== null) {
                    if ($paramPlainScope !== []) {
                        $default = DocblockParser::substituteAliases($default, $paramPlainScope, [], $ref);
                    }
                    $default = SpecialTypeResolver::resolve($default, $ref, null, $ignoredForParam);
                }

                $lowerBound = $tTag->lowerBound;
                if ($lowerBound !== null) {
                    if ($paramPlainScope !== []) {
                        $lowerBound = DocblockParser::substituteAliases($lowerBound, $paramPlainScope, [], $ref);
                    }
                    $lowerBound = SpecialTypeResolver::resolve($lowerBound, $ref, null, $ignoredForParam);
                }

                $declaredSoFar[$tTag->name] = true;
                $resolvedTemplateTypes[] = new TemplateTagValueNode($tTag->name, $bound, $tTag->description, $default, $lowerBound);
            }

            $body = $scopedPlain !== []
                ? DocblockParser::substituteAliases($entry->type, $scopedPlain, [$name => true], $ref)
                : $entry->type;
            $body = SpecialTypeResolver::resolve($body, $ref, null, $ignoredForBody);

            $currentDocAliases[$name] = new GenericTypeAlias($body, $resolvedTemplateTypes, $entry->originalName ?? $name);
        }

        // Wire sibling generic alias scopes so imported/mutually recursive generic aliases can resolve each other
        $docScopeAliases = [...$aliases, ...$currentDocImports, ...$currentDocAliases];
        self::wireGenericAliasScopes($docScopeAliases);

        // Pass 2: Expand and resolve plain aliases (which may instantiate generic aliases like `IntPair = Pair<int>`)
        foreach ($currentDocAliases as $name => $entry) {
            if (! ($entry instanceof TypeNode)) {
                continue;
            }

            $expanded = DocblockParser::substituteAliases($entry, $docScopeAliases, [$name => true], $ref);
            $currentDocAliases[$name] = SpecialTypeResolver::resolve($expanded, $ref, null, $ignoredTemplates);
        }

        foreach ([...$currentDocImports, ...$currentDocAliases] as $name => $entry) {
            if ($overrideExisting || ! isset($aliases[$name])) {
                $aliases[$name] = $entry;
            }
        }

        self::wireGenericAliasScopes($aliases);

        foreach ($aliases as $name => $entry) {
            if (! ($entry instanceof TypeNode)) {
                continue;
            }

            $substituted = DocblockParser::substituteAliases($entry, $aliases, [$name => true], $ref);
            if (
                $substituted instanceof IdentifierTypeNode
                && $substituted->getAttribute('typephp_recursive_alias_name') !== null
            ) {
                $substituted = new IdentifierTypeNode('mixed');
            }
            $aliases[$name] = $substituted;
        }

        foreach ($aliases as $name => $entry) {
            if ($entry instanceof TypeNode) {
                $aliases[$name] = DocblockParser::bindRecursiveAliases($entry, $aliases);
            }
        }
    }

    public static function buildAliasEntry(TypeAliasTagValueNode $tag): TypeNode|GenericTypeAlias
    {
        if ($tag->templateTypes === []) {
            return $tag->type;
        }

        return new GenericTypeAlias($tag->type, array_values($tag->templateTypes), $tag->alias);
    }

    /**
     * Links sibling GenericTypeAlias instances within the same declaration scope
     * so imported or mutually recursive generic aliases stay self-contained.
     *
     * @param array<string, TypeNode|GenericTypeAlias> $aliases
     */
    public static function wireGenericAliasScopes(array $aliases): void
    {
        /** @var array<string, GenericTypeAlias> $generics */
        $generics = [];
        foreach ($aliases as $name => $entry) {
            if ($entry instanceof GenericTypeAlias) {
                $generics[$name] = $entry;
            }
        }

        if (\count($generics) <= 1) {
            return;
        }

        foreach ($generics as $name => $entry) {
            $siblings = $generics;
            unset($siblings[$name]);
            $entry->scopeAliases = $entry->scopeAliases !== []
                ? [...$entry->scopeAliases, ...$siblings]
                : $siblings;
        }
    }

    /**
     * Dispatches `@phpstan-import-type` / `@psalm-import-type` resolution across classes, functions, and methods.
     *
     * @param \ReflectionClass<object>|\ReflectionFunction|\ReflectionMethod $ref
     * @param array<string, true> $visited
     */
    private static function resolveImportTagSource(
        TypeAliasImportTagValueNode $importTag,
        \ReflectionClass|\ReflectionFunction|\ReflectionMethod $ref,
        array $visited = []
    ): TypeNode|GenericTypeAlias|null {
        $rawFrom = (string) $importTag->importedFrom;

        if (str_starts_with($rawFrom, DocblockNormalizer::FUNCTION_IMPORT_PREFIX)) {
            $fnTarget = substr($rawFrom, \strlen(DocblockNormalizer::FUNCTION_IMPORT_PREFIX));
            $resolvedFn = SpecialTypeResolver::resolveFunctionName($fnTarget, $ref);

            return self::resolveImportedFunctionTypeAlias($resolvedFn, $importTag->importedAlias, $visited);
        }

        if (str_contains($rawFrom, DocblockNormalizer::METHOD_IMPORT_SEPARATOR)) {
            [$classPart, $methodName] = explode(DocblockNormalizer::METHOD_IMPORT_SEPARATOR, $rawFrom, 2);
            $declaringClass = $ref instanceof \ReflectionMethod
                ? $ref->getDeclaringClass()->getName()
                : ($ref instanceof \ReflectionClass ? $ref->getName() : null);
            $lowerClass = strtolower($classPart);

            if (($lowerClass === 'self' || $lowerClass === 'static' || $lowerClass === '$this') && $declaringClass !== null) {
                $fqcn = $declaringClass;
            } elseif ($lowerClass === 'parent' && $declaringClass !== null) {
                $parent = get_parent_class($declaringClass);
                $fqcn = $parent !== false ? $parent : $classPart;
            } else {
                $fqcn = SpecialTypeResolver::resolveFqcn($classPart, $ref);
            }

            return self::resolveImportedMethodTypeAlias($fqcn, $methodName, $importTag->importedAlias, $visited);
        }

        $fqcnSource = SpecialTypeResolver::resolveFqcn($rawFrom, $ref);
        $refFile = $ref->getFileName();
        $refNs = $ref instanceof \ReflectionMethod
            ? $ref->getDeclaringClass()->getNamespaceName()
            : $ref->getNamespaceName();

        if (
            ! str_starts_with($rawFrom, '\\')
            && $fqcnSource === $rawFrom
            && $refNs !== ''
            && ! str_contains($rawFrom, '\\')
            && ! class_exists($rawFrom, false)
            && ! interface_exists($rawFrom, false)
            && ! trait_exists($rawFrom, false)
            && ! enum_exists($rawFrom, false)
        ) {
            $fqcnSource = $refNs . '\\' . $rawFrom;
        }

        return self::resolveImportedTypeAlias(
            $fqcnSource,
            $importTag->importedAlias,
            $visited,
            $refFile !== false ? $refFile : '',
            $refNs
        );
    }

    /**
     * Resolves an imported type alias (@phpstan-import-type / @psalm-import-type) from a target class, interface, trait, or enum iteratively.
     *
     * @param array<string, true> $visited
     */
    public static function resolveImportedTypeAlias(
        string $fqcn,
        string $importedAlias,
        array $visited = [],
        string $currentFile = '',
        ?string $currentNamespace = null
    ): TypeNode|GenericTypeAlias|null {
        while (ClassNameValidator::isValid($fqcn) && (class_exists($fqcn) || interface_exists($fqcn) || trait_exists($fqcn) || enum_exists($fqcn))) {
            $chainKey = 'class:' . $fqcn . '::' . $importedAlias;
            if (isset($visited[$chainKey])) {
                return null;
            }
            $visited[$chainKey] = true;

            try {
                $stubDoc = StubManager::getClassDoc($fqcn);
                $ref = new \ReflectionClass($fqcn);
                $doc = $stubDoc ?? $ref->getDocComment();

                if ($doc === false) {
                    return null;
                }

                $phpDocNode = self::parseDocString($doc);

                $targetAliases = [];
                $extractedTemplates = self::extractTemplates($phpDocNode);
                $ignored = $extractedTemplates !== [] ? array_fill_keys(array_keys($extractedTemplates), true) : [];
                self::extractAliasesInternal($phpDocNode, $targetAliases, $ref, $ignored, $visited);

                if (isset($targetAliases[$importedAlias])) {
                    return $targetAliases[$importedAlias];
                }

                $importTags = [
                    ...$phpDocNode->getTagsByName('@psalm-import-type'),
                    ...$phpDocNode->getTagsByName('@phpstan-import-type'),
                ];

                foreach ($importTags as $tag) {
                    if ($tag->value instanceof TypeAliasImportTagValueNode) {
                        $importTag = $tag->value;
                        $localName = $importTag->importedAs ?? $importTag->importedAlias;
                        if ($localName === $importedAlias) {
                            return self::resolveImportTagSource($importTag, $ref, $visited);
                        }
                    }
                }

                return null;
            } catch (\Throwable $e) {
                DebugLog::swallowed($e); // @codeCoverageIgnore

                return null;
            }
        }

        if (ClassNameValidator::isValid($fqcn)) {
            $astAliases = ContractVisitor::resolveClassAliasesNoAutoload($fqcn, [], [], $currentFile, $currentNamespace);
            if (isset($astAliases[$importedAlias])) {
                return $astAliases[$importedAlias];
            }
        }

        return null;
    }

    /**
     * Resolves an imported type alias from a standalone function (`from function ...`).
     *
     * @param array<string, true> $visited
     */
    public static function resolveImportedFunctionTypeAlias(
        string $functionName,
        string $importedAlias,
        array $visited = []
    ): TypeNode|GenericTypeAlias|null {
        $functionName = ltrim($functionName, '\\');
        if ($functionName === '') {
            return null;
        }

        $chainKey = 'fn:' . strtolower($functionName) . '::' . $importedAlias;
        if (isset($visited[$chainKey])) {
            return null;
        }
        $visited[$chainKey] = true;

        if (! \function_exists($functionName) && ! StubManager::hasFunctionStub($functionName)) {
            return null;
        }

        try {
            $stubDoc = StubManager::getFunctionDoc($functionName);
            $ref = new \ReflectionFunction($functionName);
            $doc = $stubDoc ?? $ref->getDocComment();
            if ($doc === false) {
                return null;
            }

            $phpDocNode = self::parseDocString($doc);
            $extractedTemplates = self::extractTemplates($phpDocNode);
            $ignored = $extractedTemplates !== [] ? array_fill_keys(array_keys($extractedTemplates), true) : [];

            $targetAliases = [];
            self::extractAliasesInternal($phpDocNode, $targetAliases, $ref, $ignored, $visited);

            return $targetAliases[$importedAlias] ?? null;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return null;
        }
    }

    /**
     * Resolves an imported type alias from a class/interface/trait/enum method (`from Class::method`).
     *
     * @param array<string, true> $visited
     */
    public static function resolveImportedMethodTypeAlias(
        string $fqcn,
        string $methodName,
        string $importedAlias,
        array $visited = []
    ): TypeNode|GenericTypeAlias|null {
        $fqcn = ltrim($fqcn, '\\');
        if ($fqcn === '' || $methodName === '' || ! ClassNameValidator::isValid($fqcn)) {
            return null;
        }

        $chainKey = 'method:' . $fqcn . '::' . strtolower($methodName) . '::' . $importedAlias;
        if (isset($visited[$chainKey])) {
            return null;
        }
        $visited[$chainKey] = true;

        if (! class_exists($fqcn) && ! interface_exists($fqcn) && ! trait_exists($fqcn) && ! enum_exists($fqcn)) {
            return null;
        }

        try {
            /** @var class-string<object> $fqcn */
            $refClass = new \ReflectionClass($fqcn);
            if (! $refClass->hasMethod($methodName)) {
                return null;
            }

            $refMethod = $refClass->getMethod($methodName);
            $hierarchy = HierarchyResolver::getMethodHierarchy($refMethod, $fqcn);

            foreach ($hierarchy as $hierRef) {
                $declaringClass = $hierRef->getDeclaringClass();
                $declaringClassName = $declaringClass->getName();
                $stubDoc = StubManager::getMethodDoc($declaringClassName, $hierRef->getName());
                $doc = $stubDoc ?? $hierRef->getDocComment();
                if ($doc === false || $doc === null) {
                    continue;
                }

                $phpDocNode = self::parseDocString($doc);
                $classAliases = DocblockParser::parseClassAliases($declaringClassName);
                $classTemplates = DocblockParser::parseClassTemplates($declaringClassName);
                $methodTemplates = self::extractTemplates($phpDocNode);
                $ignored = [];
                foreach (array_keys($classTemplates) as $tName) {
                    $ignored[$tName] = true;
                }
                foreach (array_keys($methodTemplates) as $tName) {
                    $ignored[$tName] = true;
                }

                $methodScopeAliases = $classAliases;
                self::extractAliasesInternal($phpDocNode, $methodScopeAliases, $hierRef, $ignored, $visited, true);

                if (isset($methodScopeAliases[$importedAlias]) && ! (isset($classAliases[$importedAlias]) && $methodScopeAliases[$importedAlias] === $classAliases[$importedAlias])) {
                    return $methodScopeAliases[$importedAlias];
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
        }

        return null;
    }

    /**
     * Extracts a TypeNode from a class-level @property, @property-read, or @property-write docblock.
     */
    public static function extractTypeFromClassPropertyDoc(string $doc, string $propName): ?TypeNode
    {
        try {
            $phpDocNode = self::parseDocString($doc);

            foreach ($phpDocNode->getPropertyTagValues() as $tag) {
                if (ltrim($tag->propertyName, '$') === $propName) {
                    return $tag->type;
                }
            }

            foreach ($phpDocNode->getPropertyWriteTagValues() as $tag) {
                if (ltrim($tag->propertyName, '$') === $propName) {
                    return $tag->type;
                }
            }

            foreach ($phpDocNode->getPropertyReadTagValues() as $tag) {
                if (ltrim($tag->propertyName, '$') === $propName) {
                    return $tag->type;
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore malformed class docblocks
        }

        return null;
    }

    /**
     * Extracts a MethodTagValueNode from a class-level @method docblock.
     */
    public static function extractMagicMethodContract(string $doc, string $methodName): ?MethodTagValueNode
    {
        try {
            $phpDocNode = self::parseDocString($doc);
            foreach ($phpDocNode->getMethodTagValues() as $tag) {
                if ($tag->methodName === $methodName) {
                    return $tag;
                }
            }
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            // Silently ignore malformed class docblocks
        }

        return null;
    }
}
