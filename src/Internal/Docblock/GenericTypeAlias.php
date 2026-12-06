<?php

declare(strict_types=1);

namespace TypePHP\Internal\Docblock;

use PHPStan\PhpDocParser\Ast\PhpDoc\TemplateTagValueNode;
use PHPStan\PhpDocParser\Ast\Type\TypeNode;

/**
 * Immutable definition of a parameterized @phpstan-type / @psalm-type alias
 * (e.g. @phpstan-type Pair<TFirst, TSecond = TFirst> array{TFirst, TSecond}).
 *
 * @internal
 */
final class GenericTypeAlias
{
    /**
     * Sibling generic aliases from the declaring scope so imported / renamed
     * generic aliases can still expand mutually recursive or helper generic aliases.
     *
     * @var array<string, self>
     */
    public array $scopeAliases = [];

    /**
     * @param non-empty-list<TemplateTagValueNode> $templateTypes
     */
    public function __construct(
        public readonly TypeNode $type,
        public readonly array $templateTypes,
        public readonly ?string $originalName = null,
    ) {
    }
}
