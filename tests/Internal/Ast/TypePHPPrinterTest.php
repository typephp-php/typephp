<?php

declare(strict_types=1);

use PhpParser\Comment;
use PhpParser\Comment\Doc;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\Match_;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\Scalar\LNumber;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\CloningVisitor;
use PhpParser\ParserFactory;
use TypePHP\Internal\Ast\TypePHPPrinter;

/**
 * Helper to clone parsed statements and invoke TypePHPPrinter::printFormatPreserving().
 *
 * @param callable(list<Node\Stmt>): list<Node\Stmt> $mutator
 */
$printWithPrinter = static function (string $source, callable $mutator): string {
    $parser = (new ParserFactory())->createForNewestSupportedVersion();
    $origStmts = $parser->parse($source);
    expect($origStmts)->not()->toBeNull();
    /** @var list<Node\Stmt> $origStmts */
    $origTokens = $parser->getTokens();

    $traverser = new NodeTraverser();
    $traverser->addVisitor(new CloningVisitor());
    /** @var list<Node\Stmt> $clonedStmts */
    $clonedStmts = $traverser->traverse($origStmts);

    $newStmts = $mutator($clonedStmts);

    return (new TypePHPPrinter())->printFormatPreserving($newStmts, $origStmts, $origTokens);
};

describe('TypePHPPrinter Unit Tests', function () use ($printWithPrinter) {
    test('returns unmodified output when no injected markers are present', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

function plainPrinterTarget(int $a): int
{
    return $a + 1;
}
PHP;

        $printed = $printWithPrinter($source, static fn (array $stmts): array => $stmts);

        expect($printed)->toBe($source);
    });

    test('wraps expressions with typephp_needs_parens attribute in parentheses', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

$res = 1 + 2;
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            $exprStmt = $stmts[0];
            expect($exprStmt)->toBeInstanceOf(Expression::class);
            /** @var Expression $exprStmt */
            $assign = $exprStmt->expr;
            expect($assign)->toBeInstanceOf(Assign::class);
            /** @var Assign $assign */
            $assign->expr->setAttribute('typephp_needs_parens', true);

            return $stmts;
        });

        expect($printed)->toContain('$res = (1 + 2);');
    });

    test('prints match expressions with typephp_inline on a single line while preserving normal matches', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

$a = 1;
$b = match ($a) {
    1 => 'one',
    default => 'other',
};
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            $inlineMatch = new Match_(
                new Variable('a'),
                [
                    new MatchArm([new LNumber(1)], new String_('x')),
                    new MatchArm(null, new String_('y')),
                ]
            );
            $inlineMatch->setAttribute('typephp_inline', true);

            $injected = new Expression(new Assign(new Variable('m'), $inlineMatch));
            $injected->setAttribute('typephp_injected', true);

            return [$stmts[0], $injected, $stmts[1]];
        });

        $normalizedPrinted = str_replace("\r\n", "\n", $printed);

        expect($normalizedPrinted)->toContain("\$m = match (\$a) { 1 => 'x', default => 'y' };")
            ->and($normalizedPrinted)->toContain("\$b = match (\$a) {\n    1 => 'one',\n    default => 'other',\n};")
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
        ;
    });

    test('preserves exact line numbers for typephp_multiline_call forwarded arguments', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

$x = foo(
    1,
    2,
    3
);
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            $assignStmt = $stmts[0];
            expect($assignStmt)->toBeInstanceOf(Expression::class);
            /** @var Expression $assignStmt */
            $assign = $assignStmt->expr;
            expect($assign)->toBeInstanceOf(Assign::class);
            /** @var Assign $assign */
            $origCall = $assign->expr;
            expect($origCall)->toBeInstanceOf(Node\Expr\FuncCall::class);
            /** @var Node\Expr\FuncCall $origCall */
            $startLine = $origCall->getStartLine();
            $endLine = $origCall->getEndLine();

            $wrapped = new StaticCall(
                new FullyQualified('TypePHP\Internal\RuntimeTypeChecker'),
                'withPendingGeneric',
                [
                    new Arg(new String_('Box<int>')),
                    ...$origCall->args,
                ]
            );
            $wrapped->setAttribute('typephp_multiline_call', [
                'startLine' => $startLine,
                'endLine' => $endLine,
                'forwardedStartIndex' => 1,
            ]);

            $assign->expr = $wrapped;

            return $stmts;
        });

        expect($printed)->toContain("withPendingGeneric('Box<int>',")
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
        ;

        $lines = explode("\n", $printed);
        expect($lines[3])->toContain('1,')
            ->and($lines[4])->toContain('2,')
            ->and($lines[5])->toContain('3')
            ->and($lines[6])->toBe(');')
        ;
    });

    test('supports empty-list insertion in single-line and multi-line empty functions, methods, and closures', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

function emptySingleFn(): void {}

class EmptyMethodsHost
{
    public function singleLineEmpty(): void {}

    public function multiLineEmpty(): void
    {
    }
}

$singleEmptyClosure = function (): void {};

$multiEmptyClosure = function (): void {
};
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            $makeInjected = static function (string $var): Expression {
                $stmt = new Expression(new Assign(new Variable($var), new LNumber(1)));
                $stmt->setAttribute('typephp_injected', true);

                return $stmt;
            };

            /** @var Node\Stmt\Function_ $fn */
            $fn = $stmts[0];
            $fn->stmts = [$makeInjected('a')];

            /** @var Node\Stmt\Class_ $cls */
            $cls = $stmts[1];
            /** @var Node\Stmt\ClassMethod $m1 */
            $m1 = $cls->stmts[0];
            $m1->stmts = [$makeInjected('b')];
            /** @var Node\Stmt\ClassMethod $m2 */
            $m2 = $cls->stmts[1];
            $m2->stmts = [$makeInjected('c')];

            /** @var Expression $c1Stmt */
            $c1Stmt = $stmts[2];
            /** @var Assign $c1Assign */
            $c1Assign = $c1Stmt->expr;
            /** @var Node\Expr\Closure $c1 */
            $c1 = $c1Assign->expr;
            $c1->stmts = [$makeInjected('d')];

            /** @var Expression $c2Stmt */
            $c2Stmt = $stmts[3];
            /** @var Assign $c2Assign */
            $c2Assign = $c2Stmt->expr;
            /** @var Node\Expr\Closure $c2 */
            $c2 = $c2Assign->expr;
            $c2->stmts = [$makeInjected('e')];

            return $stmts;
        });

        expect((new ParserFactory())->createForNewestSupportedVersion()->parse($printed))->not()->toBeNull()
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($printed)->toContain('function emptySingleFn(): void { $a = 1; }')
            ->and($printed)->toContain('public function singleLineEmpty(): void { $b = 1; }')
            ->and($printed)->toContain('$singleEmptyClosure = function (): void { $d = 1; };')
        ;

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $printed));
        $closureIdx = array_search('$multiEmptyClosure = function (): void {', $origLines, true);
        expect($closureIdx)->not()->toBeFalse()
            ->and($transLines[$closureIdx])->toContain('$multiEmptyClosure = function (): void { $e = 1;')
            ->and($transLines[$closureIdx + 1])->toBe('};')
        ;
    });

    test('handles nested typephp_injected statements and merges consecutive injected blocks', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

function targetBlock(): int
{
    return 10;
}
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            /** @var Node\Stmt\Function_ $fn */
            $fn = $stmts[0];

            $innerInjected = new Expression(new Assign(new Variable('inner'), new LNumber(1)));
            $innerInjected->setAttribute('typephp_injected', true);

            $outerIf = new If_(new LNumber(1), ['stmts' => [$innerInjected]]);
            $outerIf->setAttribute('typephp_injected', true);

            $secondInjected = new Expression(new Assign(new Variable('second'), new Plus(new Variable('inner'), new LNumber(2))));
            $secondInjected->setAttribute('typephp_injected', true);

            /** @var list<Node\Stmt> $existing */
            $existing = $fn->stmts ?? [];
            $fn->stmts = [$outerIf, $secondInjected, ...$existing];

            return $stmts;
        });

        expect((new ParserFactory())->createForNewestSupportedVersion()->parse($printed))->not()->toBeNull()
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($printed)->toContain('{ if (1) { $inner = 1; } $second = $inner + 2;')
        ;
    });

    test('neutralizes //, #, /* */, and /** */ comments inside and immediately preceding injected blocks', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

function withComments(): int
{
    // line comment before */ closing marker
    # hash comment before
    return 1;
}
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            /** @var Node\Stmt\Function_ $fn */
            $fn = $stmts[0];
            /** @var list<Node\Stmt> $existing */
            $existing = $fn->stmts ?? [];

            $innerCommentStmt = new Expression(new Assign(new Variable('x'), new LNumber(1)), [
                'comments' => [
                    new Comment('// injected // with */ slash'),
                    new Comment('# injected hash'),
                    new Comment("/* multi\nline block */"),
                    new Doc("/** multi\n * line doc */"),
                ],
            ]);

            $outerInjectedIf = new If_(new LNumber(1), ['stmts' => [$innerCommentStmt]]);
            $outerInjectedIf->setAttribute('typephp_injected', true);

            $fn->stmts = [$outerInjectedIf, ...$existing];

            return $stmts;
        });

        expect((new ParserFactory())->createForNewestSupportedVersion()->parse($printed))->not()->toBeNull()
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($printed)->toContain('/* injected // with * / slash */')
            ->and($printed)->toContain('/* injected hash */')
            ->and($printed)->toContain('/* multi line block */')
            ->and($printed)->toContain('/** multi * line doc */')
        ;

        // Also test line comment immediately before an appended injected statement
        $sourceAppended = <<<'PHP'
<?php

function commentBeforeAppended(): void
{
    $a = 1;
    // trailing comment before */ exit check
}
PHP;

        $printedAppended = $printWithPrinter($sourceAppended, static function (array $stmts): array {
            /** @var Node\Stmt\Function_ $fn */
            $fn = $stmts[0];
            $appended = new Expression(new Assign(new Variable('out'), new LNumber(2)));
            $appended->setAttribute('typephp_injected', true);
            $fn->stmts[] = $appended;

            return $stmts;
        });

        expect((new ParserFactory())->createForNewestSupportedVersion()->parse($printedAppended))->not()->toBeNull()
            ->and(substr_count($printedAppended, "\n"))->toBe(substr_count($sourceAppended, "\n"))
            ->and($printedAppended)->toContain('/* trailing comment before * / exit check */ $out = 2;')
        ;
    });

    test('ignores fake injected markers inside string literals and heredocs', function () use ($printWithPrinter) {
        $source = <<<'PHP'
<?php

function hasFakeMarkers(): string
{
    $s = "/*__TYPEPHP_INJECTED_START__*/\n/*__TYPEPHP_INJECTED_END__*/";
    $h = <<<TXT
/*__TYPEPHP_INJECTED_START__*/
/*__TYPEPHP_INJECTED_END__*/
TXT;

    return $s . $h;
}
PHP;

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            /** @var Node\Stmt\Function_ $fn */
            $fn = $stmts[0];
            $realInjected = new Expression(
                new Assign(new Variable('guard'), new String_('/*__TYPEPHP_INJECTED_END__*/'))
            );
            $realInjected->setAttribute('typephp_injected', true);

            /** @var list<Node\Stmt> $existing */
            $existing = $fn->stmts ?? [];
            $fn->stmts = [$realInjected, ...$existing];

            return $stmts;
        });

        $normalizedPrinted = str_replace("\r\n", "\n", $printed);

        expect((new ParserFactory())->createForNewestSupportedVersion()->parse($printed))->not()->toBeNull()
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($normalizedPrinted)->toContain('$guard = \'/*__TYPEPHP_INJECTED_END__*/\';')
            ->and($normalizedPrinted)->toContain('$s = "/*__TYPEPHP_INJECTED_START__*/\n/*__TYPEPHP_INJECTED_END__*/";')
            ->and($normalizedPrinted)->toContain("<<<TXT\n/*__TYPEPHP_INJECTED_START__*/\n/*__TYPEPHP_INJECTED_END__*/\nTXT;")
        ;
    });

    test('handles empty injected statements and preserves CRLF line endings', function () use ($printWithPrinter) {
        $source = "<?php\r\n\r\nfunction crlfSingleLine(): int { return 1; }\r\n\r\n\$after = __LINE__;\r\n";

        $printed = $printWithPrinter($source, static function (array $stmts): array {
            /** @var Node\Stmt\Function_ $fn */
            $fn = $stmts[0];
            $emptyInjected = new Nop();
            $emptyInjected->setAttribute('typephp_injected', true);
            $realInjected = new Expression(new Assign(new Variable('v'), new LNumber(1)));
            $realInjected->setAttribute('typephp_injected', true);

            /** @var list<Node\Stmt> $existing */
            $existing = $fn->stmts ?? [];
            $fn->stmts = [$emptyInjected, $realInjected, ...$existing];

            return $stmts;
        });

        expect((new ParserFactory())->createForNewestSupportedVersion()->parse($printed))->not()->toBeNull()
            ->and(substr_count($printed, "\r\n"))->toBe(substr_count($source, "\r\n"))
            ->and(substr_count($printed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($printed)->toContain('function crlfSingleLine(): int { $v = 1; return 1; }')
        ;
    });
});
