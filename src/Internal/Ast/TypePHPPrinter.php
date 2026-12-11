<?php

declare(strict_types=1);

namespace TypePHP\Internal\Ast;

use PhpParser\Node;
use PhpParser\PrettyPrinter\Standard;
use PhpParser\PrettyPrinterAbstract;

/**
 * @internal
 *
 * Custom AST Printer that squashes injected TypePHP validation blocks into a single line
 * without adding trailing newlines to guarantee zero line-number drift.
 */
final class TypePHPPrinter extends Standard
{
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

        if ($node instanceof Node\Expr\StaticCall && $node->getAttribute('typephp_multiline_call') !== null) {
            return $this->printMultilineStaticCall($node);
        }

        $output = parent::p($node, $precedence, $lhsPrecedence, $parentFormatPreserved);

        if ($node instanceof Node\Stmt && $node->getAttribute('typephp_injected') === true) {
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
     * Prints a wrapped constructor StaticCall while preserving the exact start/end lines
     * of its forwarded multi-line constructor arguments.
     */
    private function printMultilineStaticCall(Node\Expr\StaticCall $node): string
    {
        /** @var array{startLine: int, endLine: int, forwardedStartIndex: int} $info */
        $info = $node->getAttribute('typephp_multiline_call');
        $startLine = $info['startLine'];
        $endLine = $info['endLine'];
        $fwdStart = $info['forwardedStartIndex'];

        $prefixArgs = [];
        for ($i = 0; $i < $fwdStart && isset($node->args[$i]); $i++) {
            $prefixArgs[] = $this->p($node->args[$i]);
        }

        $output = $this->p($node->class) . '::' . $this->p($node->name) . '(' . implode(', ', $prefixArgs);
        $cursorLine = $startLine + substr_count($output, "\n");

        $totalArgs = \count($node->args);
        for ($i = $fwdStart; $i < $totalArgs; $i++) {
            $arg = $node->args[$i];
            $comments = $arg->getComments();
            $argStartLine = $comments !== [] ? $comments[0]->getStartLine() : $arg->getStartLine();
            $leadingNewlines = ($argStartLine > $cursorLine) ? ($argStartLine - $cursorLine) : 0;

            $printedArg = $this->p($arg);
            $argNewlines = substr_count($printedArg, "\n");

            $output .= ($leadingNewlines > 0 ? ',' . str_repeat("\n", $leadingNewlines) : ', ') . $printedArg;
            $cursorLine += $leadingNewlines + $argNewlines;
        }

        $trailingNewlines = ($endLine > $cursorLine) ? ($endLine - $cursorLine) : 0;
        $output .= str_repeat("\n", $trailingNewlines) . ')';

        return $output;
    }

    /**
     * Converts single-line comments and squashes whitespace on injected statements
     * without altering string literals or attribute tokens.
     */
    private function formatInjectedStatement(string $output): string
    {
        $trimmed = trim($output);
        if ($trimmed === '') {
            return '/*__TYPEPHP_INJECTED_START__*/' . '/*__TYPEPHP_INJECTED_END__*/';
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
                    $commentBody = rtrim($token->text, "\r\n");
                    $cleaned = str_starts_with($commentBody, '//')
                        ? substr($commentBody, 2)
                        : substr($commentBody, 1);
                    $cleaned = str_replace('*/', '* /', trim($cleaned));
                    $formatted .= $cleaned !== '' ? '/* ' . $cleaned . ' */' : '/* */';
                } else {
                    $formatted .= preg_replace('/\s+/', ' ', $token->text) ?? $token->text;
                }

                continue;
            }

            if ($token->id === T_DOC_COMMENT) {
                $formatted .= preg_replace('/\s+/', ' ', $token->text) ?? $token->text;

                continue;
            }

            $formatted .= $token->text;
        }

        return '/*__TYPEPHP_INJECTED_START__*/' . trim($formatted) . '/*__TYPEPHP_INJECTED_END__*/';
    }
}
