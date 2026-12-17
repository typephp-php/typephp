<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use PhpParser\Comment;
use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\PrettyPrinterAbstract;
use PhpParser\Token;
use TypePHP\Internal\Diagnostic\DebugLog;

/**
 * @internal
 *
 * Custom AST Printer that squashes injected TypePHP validation blocks into a single line
 * without adding trailing newlines to guarantee zero line-number drift.
 */
final class TypePHPPrinter extends Standard
{
    private const MARKER_START = '/*__TYPEPHP_INJECTED_START__*/';

    private const MARKER_END = '/*__TYPEPHP_INJECTED_END__*/';

    private int $injectedDepth = 0;

    /**
     * Enables native format-preserving insertion into empty method and function statement lists.
     */
    protected function initializeEmptyListInsertionMap(): void
    {
        parent::initializeEmptyListInsertionMap();

        $this->emptyListInsertionMap[Node\Stmt\ClassMethod::class . '->stmts'] = ['{', ' ', ' '];
        $this->emptyListInsertionMap[Node\Stmt\Function_::class . '->stmts'] = ['{', ' ', ' '];
        $this->emptyListInsertionMap[Node\Expr\Closure::class . '->stmts'] = ['{', ' ', ' '];
    }

    /**
     * Performs format-preserving printing and collapses all injected statement markers
     * via lexical token analysis to guarantee zero line-number drift.
     *
     * @param array<Node> $stmts
     * @param array<Node> $origStmts
     * @param array<Token> $origTokens
     */
    public function printFormatPreserving(array $stmts, array $origStmts, array $origTokens): string
    {
        $output = parent::printFormatPreserving($stmts, $origStmts, $origTokens);

        if (! str_contains($output, self::MARKER_START)) {
            return $output;
        }

        return $this->finalizeInjectedOutput($output);
    }

    /**
     * Overrides base node printing to intercept injected statements and squash their formatting.
     */
    protected function p(
        Node $node,
        int $precedence = PrettyPrinterAbstract::MAX_PRECEDENCE,
        int $lhsPrecedence = PrettyPrinterAbstract::MAX_PRECEDENCE,
        bool $parentFormatPreserved = false
    ): string {
        if ($node->getAttribute('typephp_needs_parens') === true) {
            return '(' . parent::p($node, PrettyPrinterAbstract::MAX_PRECEDENCE, PrettyPrinterAbstract::MAX_PRECEDENCE, $parentFormatPreserved) . ')';
        }

        if ($this->injectedDepth === 0) {
            if ($node instanceof Node\Expr\StaticCall && $node->getAttribute('typephp_multiline_call') !== null) {
                return $this->printMultilineStaticCall($node);
            }

            if ($node instanceof Node\Expr\MethodCall && $node->getAttribute('typephp_multiline_call') !== null) {
                return $this->printMultilineMethodCall($node);
            }

            if ($node instanceof Node\Expr\Array_ && $node->getAttribute('typephp_multiline_array') !== null) {
                return $this->printMultilineArray($node);
            }
        }

        $isInjected = $node instanceof Node\Stmt && $node->getAttribute('typephp_injected') === true;
        if ($isInjected) {
            $this->injectedDepth++;
        }

        try {
            $output = parent::p($node, $precedence, $lhsPrecedence, $parentFormatPreserved);
        } finally {
            if ($isInjected) {
                $this->injectedDepth--;
            }
        }

        if ($isInjected && $this->injectedDepth === 0) {
            return $this->formatInjectedStatement($output);
        }

        return $output;
    }

    /**
     * Prints injected inline match expressions on a single line to preserve exact line numbers.
     */
    protected function pExpr_Match(Node\Expr\Match_ $node): string
    {
        if ($node->getAttribute('typephp_inline') === true) {
            return 'match (' . $this->p($node->cond) . ') { ' . $this->pCommaSeparated($node->arms) . ' }';
        }

        return parent::pExpr_Match($node);
    }

    /**
     * Prints a wrapped StaticCall while preserving the exact start/end lines
     * of its forwarded multi-line arguments and comments.
     */
    private function printMultilineStaticCall(Node\Expr\StaticCall $node): string
    {
        /** @var array{startLine: int, endLine: int, forwardedStartIndex: int} $info */
        $info = $node->getAttribute('typephp_multiline_call');
        $prefix = $this->p($node->class) . '::' . $this->p($node->name) . '(';

        return $this->printMultilineCallArgs($prefix, $node->args, $info['startLine'], $info['endLine'], $info['forwardedStartIndex']);
    }

    /**
     * Prints a wrapped MethodCall while preserving the exact start/end lines
     * of its forwarded multi-line arguments and comments.
     */
    private function printMultilineMethodCall(Node\Expr\MethodCall $node): string
    {
        /** @var array{startLine: int, endLine: int, forwardedStartIndex: int} $info */
        $info = $node->getAttribute('typephp_multiline_call');
        $prefix = $this->pDereferenceLhs($node->var) . '->' . $this->pObjectProperty($node->name) . '(';

        return $this->printMultilineCallArgs($prefix, $node->args, $info['startLine'], $info['endLine'], $info['forwardedStartIndex']);
    }

    /**
     * Prints a synthetic Array_ node (e.g. for by-ref internal stub argument capture)
     * while preserving each original argument's line number and comments.
     */
    private function printMultilineArray(Node\Expr\Array_ $node): string
    {
        /** @var array{startLine: int, itemsMeta: array<int, array{startLine: int, comments: array<Comment>}>} $info */
        $info = $node->getAttribute('typephp_multiline_array');
        $cursorLine = $info['startLine'];
        $itemsMeta = $info['itemsMeta'];

        $output = '[';
        $hasPrintedItem = false;
        $itemIdx = 0;

        foreach ($node->items as $item) {
            if ($item === null) {
                $itemIdx++;

                continue;
            }

            $meta = $itemsMeta[$itemIdx] ?? ['startLine' => $item->getStartLine(), 'comments' => $item->getComments()];
            $output .= $this->printPositionedItem($item, $meta['comments'], $meta['startLine'], $hasPrintedItem, $cursorLine);
            $hasPrintedItem = true;
            $itemIdx++;
        }

        return $output . ']';
    }

    /**
     * @param array<Node> $args
     */
    private function printMultilineCallArgs(
        string $callPrefix,
        array $args,
        int $startLine,
        int $endLine,
        int $fwdStart
    ): string {
        $prefixArgs = [];
        for ($i = 0; $i < $fwdStart && isset($args[$i]); $i++) {
            $prefixArgs[] = $this->p($args[$i]);
        }

        $hasPrintedArg = $prefixArgs !== [];
        $output = $callPrefix . implode(', ', $prefixArgs);
        $cursorLine = $startLine + $this->countFinalNewlines($output);

        $totalArgs = \count($args);
        for ($i = $fwdStart; $i < $totalArgs; $i++) {
            if (! isset($args[$i])) {
                continue;
            }

            $arg = $args[$i];
            $output .= $this->printPositionedItem($arg, $arg->getComments(), $arg->getStartLine(), $hasPrintedArg, $cursorLine);
            $hasPrintedArg = true;
        }

        $trailingNewlines = ($endLine > $cursorLine) ? ($endLine - $cursorLine) : 0;
        $output .= str_repeat($this->nl, $trailingNewlines) . ')';

        return $output;
    }

    /**
     * Prints an argument or array item at its original source line, preserving
     * attached comments and exact line gaps before the item.
     *
     * @param array<Comment> $comments
     */
    private function printPositionedItem(
        Node $item,
        array $comments,
        int $itemStartLine,
        bool $needsComma,
        int &$cursorLine
    ): string {
        $chunk = '';

        if ($comments !== []) {
            $firstCommentLine = $comments[0]->getStartLine();
            $leadingGap = ($firstCommentLine > $cursorLine) ? ($firstCommentLine - $cursorLine) : 0;

            if ($needsComma) {
                $chunk .= $leadingGap > 0 ? ',' . str_repeat($this->nl, $leadingGap) : ', ';
            } elseif ($leadingGap > 0) {
                $chunk .= str_repeat($this->nl, $leadingGap);
            }
            $cursorLine += $leadingGap;

            $lastWasLineComment = false;
            foreach ($comments as $cIdx => $comment) {
                if ($cIdx > 0) {
                    $cStart = $comment->getStartLine();
                    $cGap = ($cStart > $cursorLine) ? ($cStart - $cursorLine) : 0;
                    if ($lastWasLineComment && $cGap === 0) {
                        $cGap = 1;
                    }
                    if ($cGap > 0) {
                        $chunk .= str_repeat($this->nl, $cGap);
                        $cursorLine += $cGap;
                    } else {
                        $chunk .= ' ';
                    }
                }

                $cText = rtrim($comment->getText(), "\r\n");
                $chunk .= $cText;
                $cursorLine += substr_count($cText, "\n");
                $lastWasLineComment = str_starts_with($cText, '//') || (str_starts_with($cText, '#') && ! str_starts_with($cText, '#['));
            }

            $argGap = ($itemStartLine > $cursorLine) ? ($itemStartLine - $cursorLine) : 0;
            if ($lastWasLineComment && $argGap === 0) {
                $argGap = 1;
            }
            if ($argGap > 0) {
                $chunk .= str_repeat($this->nl, $argGap);
                $cursorLine += $argGap;
            } else {
                $chunk .= ' ';
            }

            $origComments = $item->getComments();
            $item->setAttribute('comments', []);

            try {
                $printedItem = $this->p($item);
            } finally {
                $item->setAttribute('comments', $origComments);
            }
        } else {
            $leadingGap = ($itemStartLine > $cursorLine) ? ($itemStartLine - $cursorLine) : 0;
            if ($needsComma) {
                $chunk .= $leadingGap > 0 ? ',' . str_repeat($this->nl, $leadingGap) : ', ';
            } elseif ($leadingGap > 0) {
                $chunk .= str_repeat($this->nl, $leadingGap);
            }
            $cursorLine += $leadingGap;

            $printedItem = $this->p($item);
        }

        $chunk .= $printedItem;
        $cursorLine += $this->countFinalNewlines($printedItem);

        return $chunk;
    }

    /**
     * Counts the exact number of newlines a printed fragment will occupy after
     * injected statement markers are finalized.
     */
    private function countFinalNewlines(string $fragment): int
    {
        if (! str_contains($fragment, self::MARKER_START)) {
            return substr_count($fragment, "\n");
        }

        $finalized = $this->finalizeInjectedOutput('<?php ' . $fragment);

        return substr_count($finalized, "\n");
    }

    /**
     * Converts single-line comments and squashes whitespace on injected statements
     * without altering string literals or attribute tokens.
     */
    private function formatInjectedStatement(string $output): string
    {
        $trimmed = trim($output);
        if ($trimmed === '') {
            return self::MARKER_START . self::MARKER_END;
        }

        $tokens = \PhpToken::tokenize('<?php ' . $trimmed);
        $formatted = '';

        foreach ($tokens as $index => $token) {
            if ($index === 0 && $token->id === T_OPEN_TAG) {
                continue;
            }

            if ($token->id === T_WHITESPACE) {
                $formatted .= ' ';

                continue;
            }

            if ($token->id === T_COMMENT) {
                if (str_starts_with($token->text, '//') || str_starts_with($token->text, '#')) {
                    $formatted .= self::lineCommentToBlock($token->text);
                } else {
                    $formatted .= self::collapseHorizontalAndVerticalWs($token->text);
                }

                continue;
            }

            if ($token->id === T_DOC_COMMENT) {
                $formatted .= self::collapseHorizontalAndVerticalWs($token->text);

                continue;
            }

            $formatted .= $token->text;
        }

        return self::MARKER_START . trim($formatted) . self::MARKER_END;
    }

    /**
     * Lexes formatted output with \PhpToken to:
     * 1. Coalesce consecutive injected statement spans onto one line.
     * 2. Neutralize preceding // or # comments into /* ... *\/ block comments.
     * 3. Collapse the single extra newline inserted by php-parser around injected blocks
     *    without touching string literals, heredocs, or closing-brace newlines.
     */
    private function finalizeInjectedOutput(string $code): string
    {
        try {
            $tokens = \PhpToken::tokenize($code);
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore

            return str_replace([self::MARKER_START, self::MARKER_END], '', $code);
        }

        $tokenCount = \count($tokens);
        if ($tokenCount === 0 || ($tokenCount === 1 && $tokens[0]->id === T_INLINE_HTML)) {
            return str_replace([self::MARKER_START, self::MARKER_END], '', $code);
        }

        /** @var list<array{type: 'ws'|'injected'|'line_comment'|'raw', text: string, nl?: string, is_close_brace?: bool}> $segments */
        $segments = [];

        for ($i = 0; $i < $tokenCount; $i++) {
            $token = $tokens[$i];

            if ($token->id === T_COMMENT && $token->text === self::MARKER_START) {
                $body = '';
                $foundEnd = false;

                for ($j = $i + 1; $j < $tokenCount; $j++) {
                    if ($tokens[$j]->id === T_COMMENT && $tokens[$j]->text === self::MARKER_END) {
                        $i = $j;
                        $foundEnd = true;

                        break;
                    }
                    $body .= $tokens[$j]->text;
                }

                if (! $foundEnd) {
                    $segments[] = ['type' => 'raw', 'text' => $body, 'is_close_brace' => false];

                    break;
                }

                $segCount = \count($segments);
                if (
                    $segCount >= 2
                    && $segments[$segCount - 1]['type'] === 'ws'
                    && $segments[$segCount - 2]['type'] === 'injected'
                ) {
                    array_pop($segments);
                    $lastIdx = $segCount - 2;
                    if ($body !== '') {
                        $segments[$lastIdx]['text'] = $segments[$lastIdx]['text'] !== ''
                            ? $segments[$lastIdx]['text'] . ' ' . $body
                            : $body;
                    }
                } elseif ($segCount >= 1 && $segments[$segCount - 1]['type'] === 'injected') {
                    $lastIdx = $segCount - 1;
                    if ($body !== '') {
                        $segments[$lastIdx]['text'] = $segments[$lastIdx]['text'] !== ''
                            ? $segments[$lastIdx]['text'] . ' ' . $body
                            : $body;
                    }
                } else {
                    $segments[] = ['type' => 'injected', 'text' => $body];
                }

                continue;
            }

            if ($token->id === T_WHITESPACE) {
                $segCount = \count($segments);
                if ($segCount > 0 && $segments[$segCount - 1]['type'] === 'ws') {
                    $segments[$segCount - 1]['text'] .= $token->text;
                } else {
                    $segments[] = ['type' => 'ws', 'text' => $token->text];
                }

                continue;
            }

            if ($token->id === T_COMMENT && (str_starts_with($token->text, '//') || str_starts_with($token->text, '#'))) {
                $withoutNl = rtrim($token->text, "\r\n");
                $nl = substr($token->text, \strlen($withoutNl));
                $segments[] = ['type' => 'line_comment', 'text' => $withoutNl, 'nl' => $nl];

                continue;
            }

            $segments[] = [
                'type' => 'raw',
                'text' => $token->text,
                'is_close_brace' => ($token->text === '}'),
            ];
        }

        // Pass 2: Neutralize any line comment (// or #) immediately preceding an injected block
        /** @var list<array{type: 'ws'|'injected'|'line_comment'|'raw', text: string, nl?: string, is_close_brace?: bool}> $normalized */
        $normalized = [];
        $segCount = \count($segments);

        for ($i = 0; $i < $segCount; $i++) {
            $seg = $segments[$i];

            if ($seg['type'] === 'line_comment') {
                $nextIsInjected = isset($segments[$i + 1]) && $segments[$i + 1]['type'] === 'injected';
                $nextWsThenInjected = isset($segments[$i + 1], $segments[$i + 2])
                    && $segments[$i + 1]['type'] === 'ws'
                    && $segments[$i + 2]['type'] === 'injected';

                if ($nextIsInjected || $nextWsThenInjected) {
                    $normalized[] = [
                        'type' => 'raw',
                        'text' => self::lineCommentToBlock($seg['text']),
                        'is_close_brace' => false,
                    ];

                    $commentNl = $seg['nl'] ?? '';
                    if ($commentNl !== '') {
                        if ($nextWsThenInjected) {
                            $segments[$i + 1]['text'] = $commentNl . $segments[$i + 1]['text'];
                        } else {
                            $normalized[] = ['type' => 'ws', 'text' => $commentNl];
                        }
                    }

                    continue;
                }

                $normalized[] = [
                    'type' => 'raw',
                    'text' => $seg['text'] . ($seg['nl'] ?? ''),
                    'is_close_brace' => false,
                ];

                continue;
            }

            $normalized[] = $seg;
        }

        // Pass 3: Collapse the single insertion newline around each injected segment
        $normCount = \count($normalized);
        for ($i = 0; $i < $normCount; $i++) {
            if ($normalized[$i]['type'] !== 'injected') {
                continue;
            }

            if (
                $i > 0
                && $normalized[$i - 1]['type'] === 'ws'
                && (str_contains($normalized[$i - 1]['text'], "\n") || str_contains($normalized[$i - 1]['text'], "\r"))
            ) {
                $normalized[$i - 1]['text'] = self::stripLastNewline($normalized[$i - 1]['text']);

                continue;
            }

            if (
                isset($normalized[$i + 1])
                && $normalized[$i + 1]['type'] === 'ws'
                && (str_contains($normalized[$i + 1]['text'], "\n") || str_contains($normalized[$i + 1]['text'], "\r"))
            ) {
                $after = $normalized[$i + 2] ?? null;
                if ($after !== null && ! ($after['type'] === 'raw' && ($after['is_close_brace'] ?? false))) {
                    $normalized[$i + 1]['text'] = self::stripFirstNewline($normalized[$i + 1]['text']);
                }
            }
        }

        $result = '';
        foreach ($normalized as $seg) {
            $result .= $seg['text'];
        }

        return $result;
    }

    private static function lineCommentToBlock(string $comment): string
    {
        $body = rtrim($comment, "\r\n");
        $cleaned = str_starts_with($body, '//') ? substr($body, 2) : substr($body, 1);
        $cleaned = str_replace('*/', '* /', trim($cleaned));

        return $cleaned !== '' ? '/* ' . $cleaned . ' */' : '/* */';
    }

    private static function collapseHorizontalAndVerticalWs(string $text): string
    {
        $len = \strlen($text);
        $out = '';
        $inWs = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $text[$i];
            if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r" || $ch === "\v" || $ch === "\f") {
                if (! $inWs) {
                    $out .= ' ';
                    $inWs = true;
                }
            } else {
                $out .= $ch;
                $inWs = false;
            }
        }

        return $out;
    }

    private static function stripLastNewline(string $ws): string
    {
        $len = \strlen($ws);
        $lfPos = strrpos($ws, "\n");
        $crPos = strrpos($ws, "\r");
        $nlEnd = max($lfPos === false ? -1 : $lfPos, $crPos === false ? -1 : $crPos);

        if ($nlEnd < 0) {
            return $ws;
        }

        $nlStart = $nlEnd;
        if ($nlStart > 0 && $ws[$nlStart] === "\n" && $ws[$nlStart - 1] === "\r") {
            $nlStart--;
        }

        while ($nlStart > 0 && ($ws[$nlStart - 1] === ' ' || $ws[$nlStart - 1] === "\t")) {
            $nlStart--;
        }

        $afterEnd = $nlEnd + 1;
        while ($afterEnd < $len && ($ws[$afterEnd] === ' ' || $ws[$afterEnd] === "\t")) {
            $afterEnd++;
        }

        return substr($ws, 0, $nlStart) . ' ' . substr($ws, $afterEnd);
    }

    private static function stripFirstNewline(string $ws): string
    {
        $len = \strlen($ws);
        $lfPos = strpos($ws, "\n");
        $crPos = strpos($ws, "\r");

        if ($lfPos === false && $crPos === false) {
            return $ws;
        }

        if ($crPos !== false && ($lfPos === false || $crPos < $lfPos)) {
            $nlStart = $crPos;
            $nlEnd = ($crPos + 1 < $len && $ws[$crPos + 1] === "\n") ? $crPos + 1 : $crPos;
        } else {
            $nlStart = $lfPos;
            $nlEnd = $lfPos;
        }

        while ($nlStart > 0 && ($ws[$nlStart - 1] === ' ' || $ws[$nlStart - 1] === "\t")) {
            $nlStart--;
        }

        $afterEnd = $nlEnd + 1;
        while ($afterEnd < $len && ($ws[$afterEnd] === ' ' || $ws[$afterEnd] === "\t")) {
            $afterEnd++;
        }

        return substr($ws, 0, $nlStart) . ' ' . substr($ws, $afterEnd);
    }
}
