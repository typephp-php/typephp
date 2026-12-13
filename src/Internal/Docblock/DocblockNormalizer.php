<?php

declare(strict_types=1);

namespace TypePHP\Internal\Docblock;

/**
 * Normalizes PHPDoc comment strings before AST parsing.
 * Converts class-specific shapes like stdClass{id: int} into intersection shapes (stdClass & object{id: int}).
 * Normalizes variadic tuple spread syntax (...Type[] and ...list<Type>) into PHPStan-compliant ...<Type> syntax.
 * Normalizes unqualified wildcard bitmasks (int-mask-of<E_*>) into quoted string literals.
 * Normalizes unparenthesized nested callable return types into right-associative parenthesized callables.
 *
 * @internal
 */
final class DocblockNormalizer
{
    public const FUNCTION_IMPORT_PREFIX = '__typephp_fn__';

    public const METHOD_IMPORT_SEPARATOR = '__typephp_method__';

    /**
     * Built-in PHPStan shape keywords that should remain un-wrapped.
     */
    private const BUILTIN_SHAPE_KEYWORDS = [
        'array',
        'list',
        'non-empty-array',
        'non-empty-list',
        'object',
    ];

    /**
     * Normalizes custom class shapes inside docblock text into PHPStan-compatible intersection shapes.
     * Uses fast string guards to bypass regex execution when special patterns are absent.
     */
    public static function normalize(string $doc): string
    {
        $hasAt = str_contains($doc, '@');

        if (! $hasAt && str_starts_with(ltrim($doc), '/**')) {
            return $doc;
        }

        if ($hasAt) {
            if (str_contains($doc, "\n")) {
                $doc = preg_replace(
                    '/(@(?:phpstan-|psalm-)?(?:param-out|param|return|var|self-out|this-out|template-bind|throws))[ \t]*\r?\n[ \t]*\*[ \t]+(?![@*\/])/m',
                    '$1 ',
                    $doc
                ) ?? $doc;
            }

            if (substr_count($doc, '@') > 1) {
                $doc = preg_replace_callback(
                    '/(?:\/\*\*|^\s*\*)\s*@[a-zA-Z0-9_-]+[^\r\n]*/m',
                    static function (array $matches): string {
                        return preg_replace(
                            '/([^\r\n*\/ \t])[ \t]+(@(?:phpstan-|psalm-|template-)?(?:param-out|param|return|var|template(?:-covariant|-contravariant|-bind)?|self-out|this-out|type|import-type|extends|implements|use|property(?:-read|-write)?|method)\b)/',
                            "$1\n * $2",
                            $matches[0]
                        ) ?? $matches[0];
                    },
                    $doc
                ) ?? $doc;
            }

            if (str_contains($doc, 'param-out') && str_contains($doc, '&')) {
                $doc = preg_replace(
                    '/(@(?:phpstan-|psalm-)?param-out\s+[^\r\n]+?)\s*&\s*(\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)(?=\s|$|\*\/)/',
                    '$1 $2',
                    $doc
                ) ?? $doc;
            }

            if (str_contains($doc, '-type') && str_contains($doc, '=')) {
                $doc = preg_replace('/(@(?:phpstan|psalm)-type\s+[a-zA-Z0-9_\x80-\xff]+)\s*=\s*/', '$1 ', $doc) ?? $doc;
            }

            if (str_contains($doc, 'import-type')) {
                $doc = preg_replace(
                    '/(@(?:phpstan|psalm)-import-type\s+[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\s+from)\s+function\s+(\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\\\\\x80-\xff]*)(?:\(\))?(?=\s|$|\*\/)/i',
                    '$1 ' . self::FUNCTION_IMPORT_PREFIX . '$2',
                    $doc
                ) ?? $doc;

                if (str_contains($doc, '::')) {
                    $doc = preg_replace(
                        '/(@(?:phpstan|psalm)-import-type\s+[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\s+from)\s+(\\\\?[a-zA-Z_\x80-\xff][a-zA-Z0-9_\\\\\x80-\xff]*)::([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)(?:\(\))?(?=\s|$|\*\/)/i',
                        '$1 $2' . self::METHOD_IMPORT_SEPARATOR . '$3',
                        $doc
                    ) ?? $doc;
                }
            }

            if (str_contains($doc, '@self-out') && ! str_contains($doc, '@phpstan-self-out') && ! str_contains($doc, '@psalm-self-out')) {
                $doc = preg_replace('/@self-out\b/', '@phpstan-self-out', $doc) ?? $doc;
            }

            if (str_contains($doc, '@this-out') && ! str_contains($doc, '@phpstan-this-out') && ! str_contains($doc, '@psalm-this-out')) {
                $doc = preg_replace('/@this-out\b/', '@phpstan-this-out', $doc) ?? $doc;
            }
        }

        if (stripos($doc, 'static') !== false && stripos($doc, 'closure') !== false) {
            $doc = preg_replace('/(?:\(\s*static\s+Closure\s*\)|static\s+Closure\b)/i', 'static-closure', $doc) ?? $doc;
        }

        if (stripos($doc, 'callable') !== false || stripos($doc, 'closure') !== false) {
            $doc = preg_replace(
                '/(callable|Closure|static-closure)(<(?>(?:[^<>]+|(?2)))*>)?\s*(\((?:[^()]|\((?:[^()]|\([^()]*\))*\))*\))(?!\s*:)/i',
                '$1$2$3: mixed',
                $doc
            ) ?? $doc;

            if (str_contains($doc, ':')) {
                $doc = self::normalizeNestedCallables($doc);
            }
        }

        if (str_contains($doc, 'int-mask-of') && str_contains($doc, '*')) {
            $doc = preg_replace('/int-mask-of<\s*([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\*)\s*>/', 'int-mask-of<"$1">', $doc) ?? $doc;
        }

        if (str_contains($doc, '...')) {
            $doc = preg_replace('/(\.\.\.\s*)([a-zA-Z0-9_\x80-\xff\\\\]+)\[\]/', '$1<$2>', $doc) ?? $doc;
            $doc = preg_replace(
                '/(\.\.\.\s*)(?:non-empty-list|non-empty-array|list|array)<((?:[^<>]|(?<angles><(?:[^<>]|(?&angles))*>))*)>/',
                '$1<$2>',
                $doc
            ) ?? $doc;
        }

        if ($hasAt && str_contains($doc, '$')) {
            $doc = preg_replace('/([ \t]*\*[ \t]*(?:\|[^\r\n]+|\@[a-zA-Z\-]+[^\r\n]+))[ \t]*\r?\n[ \t]*\*[ \t]*(\$[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\b/', '$1 $2', $doc) ?? $doc;
        }

        if (! str_contains($doc, '{')) {
            return $doc;
        }

        return self::normalizeShapes($doc);
    }

    /**
     * Normalizes unparenthesized nested callable return types into right-associative parenthesized callables:
     * callable(int): callable(string): bool  ==>  callable(int): (callable(string): bool)
     */
    private static function normalizeNestedCallables(string $doc): string
    {
        $len = \strlen($doc);
        $result = '';
        $i = 0;

        while ($i < $len) {
            if ($doc[$i] === ':') {
                $j = $i + 1;
                while ($j < $len && ($doc[$j] === ' ' || $doc[$j] === "\t")) {
                    $j++;
                }

                if ($j < $len && $doc[$j] === '(') {
                    $result .= $doc[$i];
                    $i++;

                    continue;
                }

                $remaining = substr($doc, $j);
                if (preg_match('/^(callable|Closure|static-closure)(?<angles><(?:[^<>]|(?&angles))*>)?\s*\(/i', $remaining) === 1) {
                    $result .= ': (';

                    $k = $j;
                    $parenDepth = 0;
                    $braceDepth = 0;
                    $angleDepth = 0;
                    $bracketDepth = 0;

                    while ($k < $len) {
                        $char = $doc[$k];

                        if ($char === '(') {
                            $parenDepth++;
                        } elseif ($char === ')') {
                            if ($parenDepth === 0) {
                                break;
                            }
                            $parenDepth--;
                        } elseif ($char === '{') {
                            $braceDepth++;
                        } elseif ($char === '}') {
                            if ($braceDepth === 0) {
                                break;
                            }
                            $braceDepth--;
                        } elseif ($char === '<') {
                            $angleDepth++;
                        } elseif ($char === '>') {
                            if ($angleDepth === 0) {
                                break;
                            }
                            $angleDepth--;
                        } elseif ($char === '[') {
                            $bracketDepth++;
                        } elseif ($char === ']') {
                            if ($bracketDepth === 0) {
                                break;
                            }
                            $bracketDepth--;
                        } elseif ($char === ',' && $parenDepth === 0 && $braceDepth === 0 && $angleDepth === 0 && $bracketDepth === 0) {
                            break;
                        } elseif (($char === ' ' || $char === "\t" || $char === "\r" || $char === "\n") && $parenDepth === 0 && $braceDepth === 0 && $angleDepth === 0 && $bracketDepth === 0) {
                            $afterWs = substr($doc, $k);

                            if (preg_match('/^\s+(\$[a-zA-Z_\x80-\xff]|\*\/|\*|\r|\n)/', $afterWs) === 1) {
                                break;
                            }

                            if (preg_match('/^\s+([a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\s*\(/', $afterWs, $nameMatch) === 1) {
                                $word = strtolower($nameMatch[1]);
                                if (! \in_array($word, ['callable', 'closure', 'static-closure', 'array', 'list', 'object', 'iterable'], true)) {
                                    break;
                                }
                            }
                        }

                        $k++;
                    }

                    $nestedCallableSubstring = substr($doc, $j, $k - $j);
                    $normalizedNested = self::normalizeNestedCallables($nestedCallableSubstring);

                    $result .= $normalizedNested . ')';
                    $i = $k;

                    continue;
                }
            }

            $result .= $doc[$i];
            $i++;
        }

        return $result;
    }

    /**
     * Normalizes custom class shapes supporting arbitrary nested balanced braces via PCRE recursion.
     */
    private static function normalizeShapes(string $doc): string
    {
        $pattern = '/(\\\\?[a-zA-Z_\x80-\xff][\\\\a-zA-Z0-9_\x80-\xff]*)\s*\{((?:[^{}]+|\{(?2)\})*)\}/s';

        return preg_replace_callback(
            $pattern,
            function (array $matches): string {
                $className = $matches[1];
                $shapeBody = self::normalizeShapes($matches[2]);
                $shapeBody = self::quoteShapeConstantKeys($shapeBody);

                $lower = strtolower(ltrim($className, '\\'));
                if (\in_array($lower, self::BUILTIN_SHAPE_KEYWORDS, strict: true)) {
                    return $className . '{' . $shapeBody . '}';
                }

                return '(' . $className . '&object{' . $shapeBody . '})';
            },
            $doc
        ) ?? $doc;
    }

    /**
     * Quotes unquoted Class::CONST keys inside array/object shape bodies for phpdoc-parser compatibility,
     * leaving class constants inside conditional type expressions untouched.
     */
    private static function quoteShapeConstantKeys(string $shapeBody): string
    {
        if (! str_contains($shapeBody, '::') || ! str_contains($shapeBody, ':')) {
            return $shapeBody;
        }

        return preg_replace(
            '/(^|,)((?:\s|\*(?!\/))*)(\\\\?[a-zA-Z_\x80-\xff][\\\\a-zA-Z0-9_\x80-\xff]*::[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*)\s*(\??:)/',
            '$1$2"$3"$4',
            $shapeBody
        ) ?? $shapeBody;
    }
}
