<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;

describe('Line Number Preservation', function () {
    test('transforms code without shifting original line numbers for parameter checks', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @param positive-int $number
 */
function number(int $number): int
{
    return $number;
}

number(-5);
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_params.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origCallLine = array_search('number(-5);', array_map('trim', $origLines), true);
        $transCallLine = array_search('number(-5);', array_map('trim', $transLines), true);

        expect($transCallLine)->toBe($origCallLine);
    });

    test('transforms constructor property promotion without shifting caller line numbers', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class Numbers
{
    /**
     * @param int[] $numbers
     */
    public function __construct(public array $numbers)
    {
    }
}

new Numbers(['a', 'b', 'c', 1]);
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_cpm.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origCallLine = array_search("new Numbers(['a', 'b', 'c', 1]);", array_map('trim', $origLines), true);
        $transCallLine = array_search("new Numbers(['a', 'b', 'c', 1]);", array_map('trim', $transLines), true);

        expect($transCallLine)->toBe($origCallLine);
    });

    test('transforms single-line empty methods and constructors without shifting line numbers', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class SingleLineBlocks
{
    public function __construct() {}

    public function emptyMethod(): void {}
    
    /** @param string $val */
    public function doNothing(string $val) {}
}

$obj = new SingleLineBlocks();
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_single_line.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origCallLine = array_search('$obj = new SingleLineBlocks();', array_map('trim', $origLines), true);
        $transCallLine = array_search('$obj = new SingleLineBlocks();', array_map('trim', $transLines), true);

        expect($transCallLine)->toBe($origCallLine);
    });

    test('transforms generic single-line constructors perfectly (Edge Case Reproduction)', function () {
        $source = <<<'PHP'
<?php

namespace App;

/**
 * Covariant Producer Wrapper with single-line constructor
 * 
 * @template-covariant T
 */
class Producer
{
    /** @param T $item */
    public function __construct(public mixed $item) {} 
}

$p = new Producer('test');
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_producer.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origCallLine = array_search("\$p = new Producer('test');", array_map('trim', $origLines), true);
        $transCallLine = array_search("\$p = new Producer('test');", array_map('trim', $transLines), true);

        expect($transCallLine)->toBe($origCallLine);
    });

    test('preserves executable code when single line comments precede injected statements', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @param positive-int $id
 * @return positive-int
 */
function testTrailingCommentFunc(int $id): int
{
    $val = $id;
    // Single line trailing comment before return
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_comment.php');

        expect($transformed)->toContain('/* Single line trailing comment before return */')
            ->and($transformed)->toContain('RuntimeTypeChecker::checkReturn')
        ;
    });

    test('does not corrupt URLs containing double slashes in string literals', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

class Example
{
    public function show(): void
    {
        echo 'https://example.test/path';
    }
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_url.php');

        expect($transformed)->toContain("'https://example.test/path'")
            ->and($transformed)->not()->toContain('https:/*')
        ;

        $tokens = token_get_all($transformed);
        expect($tokens)->toBeArray();
    });

    test('does not corrupt strings containing hashtags in string literals', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace App;

class HashExample
{
    public function show(): void
    {
        $color = '#FF0000';
    }
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_hash.php');

        expect($transformed)->toContain("'#FF0000'")
            ->and($transformed)->not()->toContain('/*')
        ;
    });

    test('preserves exact line numbers when a multi-line array return is followed by subsequent method calls', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class MultiLineReturnFixture
{
    /**
     * @return array<string, list<int>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'is_locked' => ['boolean'],
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public function insert(array $data): void
    {
        // logic
    }
}

$targetCall = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_multiline_return_drift.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origIndex = array_search('$targetCall = true;', array_map('trim', $origLines), true);
        $transIndex = array_search('$targetCall = true;', array_map('trim', $transLines), true);

        expect($transIndex)->toBe($origIndex)
            ->and($origIndex)->toBe(27)
        ;
    });

    test('points to exact return statement start line when multi-line return array contract fails', function () {
        $sysTemp = realpath(sys_get_temp_dir());
        $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
        $tempDir = $baseTemp . '/typephp_multiline_test_' . uniqid();
        mkdir($tempDir, 0777, true);

        $canonicalDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
        $scriptPath = $canonicalDir . '/multiline_return_test.php';

        $code = <<<'PHP'
<?php

declare(strict_types=1);

class ReturnLineCheckFixture
{
    /**
     * @return array<string, list<int>>
     */
    public function rules(): array
    {
        return [
            'title' => ['required', 'string'],
        ];
    }
}

(new ReturnLineCheckFixture())->rules();
PHP;

        file_put_contents($scriptPath, $code);

        try {
            Config::set([
                'include' => [
                    $canonicalDir . '/**',
                ],
                'exclude' => [
                    'vendor/**',
                ],
            ]);
            StreamWrapper::register();

            require $scriptPath;
            $caught = false;
        } catch (TypePHP\Exception\TypeError $e) {
            $caught = true;
            expect($e->getLine())->toBe(12);
        } finally {
            Config::reset();
            if (file_exists($scriptPath)) {
                @unlink($scriptPath);
            }
            if (is_dir($tempDir)) {
                @rmdir($tempDir);
            }
        }

        expect($caught)->toBeTrue();
    });

    test('preserves exact line numbers when a constructor has multi-line parameters and an empty body', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class MultiLineEmptyConstructor
{
    /**
     * @param positive-int $id
     * @param non-empty-string $name
     */
    public function __construct(
        private int $id,
        private string $name
    ) {}
}

$targetCall = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_multiline_empty_ctor.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origIndex = array_search('$targetCall = true;', array_map('trim', $origLines), true);
        $transIndex = array_search('$targetCall = true;', array_map('trim', $transLines), true);

        expect($transIndex)->toBe($origIndex)
            ->and($origIndex)->toBe(16)
        ;
    });

    test('preserves exact line numbers across preceding multi-line methods when a trailing class has a single-line empty {} method with @param', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class PaymentService
{
    /**
     * @param positive-int $amount
     * @param array{gateway: 'stripe'|'paypal', currency: non-empty-string} $options
     * @return non-empty-string
     */
    public function charge(int $amount, array $options): string
    {
        return 'ok';
    }
}

class Report
{
    /**
     * @param array<string, list<int>> $scores
     * @return array<string, int>
     */
    public function totals(array $scores): array
    {
        return array_map('array_sum', $scores);
    }

    /** @return array<string, int> */
    public function broken(): array
    {
        return ['a' => 1, 'b' => 'two'];
    }
}

class Cart
{
    /** @param array<string, int> $items */
    public function insert(array $items): void {}
}
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_three_classes_drift.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines))
            ->and(trim($transLines[11]))->toBe('public function charge(int $amount, array $options): string')
            ->and(trim($transLines[13]))->toBe("return 'ok';")
            ->and(trim($transLines[17]))->toBe('class Report')
            ->and(trim($transLines[23]))->toBe('public function totals(array $scores): array')
            ->and($transLines[25])->toContain('RuntimeTypeChecker::checkReturn')
            ->and(trim($transLines[29]))->toBe('public function broken(): array')
            ->and($transLines[31])->toContain('RuntimeTypeChecker::checkReturn')
            ->and(trim($transLines[35]))->toBe('class Cart')
            ->and($transLines[38])->toContain('public function insert(array $items): void {')
        ;
    });

    test('distinguishes multi-line empty methods from single-line empty {} methods in the same file without line drift', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class MixedEmptyMethods
{
    /**
     * @param positive-int $id
     */
    public function multiLineEmpty(int $id): void
    {
    }

    /**
     * @param non-empty-string $name
     */
    public function singleLineEmpty(string $name): void {}
}

$targetLineAfterClass = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_mixed_empty_methods.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines))
            ->and(trim($transLines[9]))->toBe('public function multiLineEmpty(int $id): void')
            ->and($transLines[16])->toContain('public function singleLineEmpty(string $name): void {')
            ->and(trim($transLines[19]))->toBe('$targetLineAfterClass = true;')
        ;
    });

    test('STRESS TEST 1: Large file with 7 classes mixing Allman, K&R, 1-line, and empty method styles preserves line numbers 1-to-1', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\StressTest;

class ServiceOne
{
    /**
     * @param positive-int $code
     * @return non-empty-string
     */
    public function allmanStyle(int $code): string
    {
        return "code_{$code}";
    }
}

class ServiceTwo
{
    /**
     * @param non-empty-string $label
     */
    public function sameLineBrace(string $label): void {
        echo $label;
    }

    /** @param int $val */
    public function singleLineEmpty(int $val): void {}
}

interface ContractThree
{
    public function abstractMethod(int $x): string;
}

class ServiceFour implements ContractThree
{
    public function abstractMethod(int $x): string
    {
        return (string) $x;
    }

    /**
     * @param mixed &$id
     * @param-out positive-int $id
     */
    public function paramOutMethod(mixed &$id): void
    {
        $id = 42;
    }
}

class ServiceFive
{
    /**
     * @return \Generator<string, positive-int>
     */
    public function streamRecords(): \Generator
    {
        yield 'first' => 10;
        yield 'second' => 20;
    }
}

class ServiceSix
{
    /** @param positive-int $counter */
    public function emptyMultiLine(int $counter): void
    {
    }
}

class ServiceSeven
{
    /** @param list<positive-int> $items */
    public function trailingEmpty(array $items): void {}
}

$finalLandmarkLine = 'end_of_file_check';
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_mega_stress_drift.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        // Verify landmarks across the entire 90+ line file
        $landmarks = [
            'class ServiceOne',
            'public function allmanStyle(int $code): string',
            'class ServiceTwo',
            'public function sameLineBrace(string $label): void {',
            'interface ContractThree',
            'class ServiceFour implements ContractThree',
            'public function paramOutMethod(mixed &$id): void',
            'class ServiceFive',
            'public function streamRecords(): \Generator',
            'class ServiceSix',
            'public function emptyMultiLine(int $counter): void',
            'class ServiceSeven',
            'public function trailingEmpty(array $items): void {',
            '$finalLandmarkLine = \'end_of_file_check\';',
        ];

        foreach ($landmarks as $landmark) {
            $origIdx = null;
            $transIdx = null;

            foreach ($origLines as $idx => $line) {
                if (str_contains($line, $landmark)) {
                    $origIdx = $idx;

                    break;
                }
            }

            foreach ($transLines as $idx => $line) {
                if (str_contains($line, $landmark)) {
                    $transIdx = $idx;

                    break;
                }
            }

            expect($transIdx)->not()->toBeNull("Failed finding transformed landmark: {$landmark}")
                ->and($transIdx)->toBe($origIdx, "Line drift on landmark: {$landmark}")
            ;
        }
    });

    test('STRESS TEST 2: Preserves line numbers when standalone functions mix with inline @var, compound operators, and destructuring', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @param positive-int $id
 * @return non-empty-string
 */
function firstWorker(int $id): string
{
    /** @var positive-int $localScore */
    $localScore = $id;
    $localScore += 5;

    return "worker_{$localScore}";
}

/**
 * @param array{id: positive-int, name: non-empty-string} $data
 */
function secondWorker(array $data): void
{
    ['id' => $id, 'name' => $name] = $data;
}

/** @param int $opt */
function thirdEmptyWorker(int $opt): void {}

$endOfFunctionStress = 100;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_functions_stress_drift.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $origEnd = array_search('$endOfFunctionStress = 100;', array_map('trim', $origLines), true);
        $transEnd = array_search('$endOfFunctionStress = 100;', array_map('trim', $transLines), true);

        expect($transEnd)->toBe($origEnd);
    });

    test('STRESS TEST 3: Constructor and methods with DocBlocks preserve exact line numbers', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class MultiParamClass
{
    /**
     * @param positive-int $a
     * @param non-empty-string $b
     * @param list<int> $c
     */
    public function __construct(public int $a, public string $b, public array $c = [])
    {
    }

    /**
     * @param positive-int $multiplier
     * @return positive-int
     */
    public function compute(int $multiplier): int
    {
        return $this->a * $multiplier;
    }
}

$endOfConstructorTest = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_ctor_multiline_trailing.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $landmarks = [
            'public function __construct(public int $a, public string $b, public array $c = [])',
            'public function compute(int $multiplier): int',
            '$this->a * $multiplier',
            '$endOfConstructorTest = true;',
        ];

        $findLineIndex = static function (string $needle, array $lines): int {
            foreach ($lines as $idx => $line) {
                if (str_contains($line, $needle)) {
                    return $idx;
                }
            }

            return -1;
        };

        foreach ($landmarks as $landmark) {
            $origLine = $findLineIndex($landmark, $origLines);
            $transLine = $findLineIndex($landmark, $transLines);

            expect($transLine)
                ->toBeGreaterThan(-1, "Landmark not found in transformed source: '{$landmark}'")
                ->toBe($origLine, "Line drift detected on landmark: '{$landmark}'")
            ;
        }
    });

    test('STRESS TEST 4: Preserves exact line numbers when method contains inline @var, assignment, mutation, and return', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class MultiParamClassWithVar
{
    /**
     * @param positive-int $a
     * @param non-empty-string $b
     * @param list<int> $c
     */
    public function __construct(public int $a, public string $b, public array $c = [])
    {
    }

    /**
     * @param positive-int $multiplier
     * @return positive-int
     */
    public function compute(int $multiplier): int
    {
        /** @var positive-int $intermediate */
        $intermediate = $this->a * $multiplier;
        $intermediate += 10;

        return $intermediate;
    }
}

$endOfMultiStatementTest = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_method_with_var_and_return.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $findLineIndex = static function (string $needle, array $lines): int {
            foreach ($lines as $idx => $line) {
                if (str_contains($line, $needle)) {
                    return $idx;
                }
            }

            return -1;
        };

        $landmarks = [
            'class MultiParamClassWithVar',
            'public function __construct(public int $a, public string $b, public array $c = [])',
            'public function compute(int $multiplier): int',
            '/** @var positive-int $intermediate */',
            '$this->a * $multiplier',
            '$endOfMultiStatementTest = true;',
        ];

        foreach ($landmarks as $landmark) {
            $origLine = $findLineIndex($landmark, $origLines);
            $transLine = $findLineIndex($landmark, $transLines);

            expect($transLine)
                ->toBeGreaterThan(-1, "Landmark not found in transformed source: '{$landmark}'")
                ->toBe($origLine, "Line drift detected on landmark: '{$landmark}'")
            ;
        }

        $origVarAssignLine = $findLineIndex('$this->a * $multiplier', $origLines);
        $transVarAssignLine = $findLineIndex('$this->a * $multiplier', $transLines);
        expect($transVarAssignLine)->toBe($origVarAssignLine, 'Line drift detected on variable assignment')
            ->and($transLines[$transVarAssignLine])->toContain('RuntimeTypeChecker::checkVariable')
        ;
        $origMutationLine = $findLineIndex('$intermediate += 10;', $origLines);
        $transMutationLine = $findLineIndex('$intermediate + 10', $transLines);
        expect($transMutationLine)->toBe($origMutationLine, 'Line drift detected on compound assignment mutation')
            ->and($transLines[$transMutationLine])->toContain('RuntimeTypeChecker::checkVariable')
        ;

        $origReturnLine = $findLineIndex('return $intermediate;', $origLines);
        $transReturnLine = $findLineIndex('RuntimeTypeChecker::checkReturn', $transLines);
        expect($transReturnLine)->toBe($origReturnLine, 'Line drift detected on return statement check')
            ->and($transLines[$transReturnLine])->toContain('$intermediate')
        ;
    });

    test('STRESS TEST 5: Multi-line parameters with compact trailing ") {}" preserves line numbers', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class CompactTrailingConstructor
{
    /**
     * @param positive-int $a
     * @param non-empty-string $b
     * @param list<int> $c
     */
    public function __construct(
        public int $a,
        public string $b,
        public array $c = []
    ) {}

    /**
     * @param positive-int $multiplier
     * @return positive-int
     */
    public function compute(int $multiplier): int
    {
        return $this->a * $multiplier;
    }
}

$endOfCompactConstructorTest = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_compact_trailing_ctor.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $findLineIndex = static function (string $needle, array $lines): int {
            foreach ($lines as $idx => $line) {
                if (str_contains($line, $needle)) {
                    return $idx;
                }
            }

            return -1;
        };

        $landmarks = [
            'class CompactTrailingConstructor',
            'public function compute(int $multiplier): int',
            '$this->a * $multiplier',
            '$endOfCompactConstructorTest = true;',
        ];

        foreach ($landmarks as $landmark) {
            $origLine = $findLineIndex($landmark, $origLines);
            $transLine = $findLineIndex($landmark, $transLines);

            expect($transLine)
                ->toBeGreaterThan(-1, "Landmark not found in transformed source: '{$landmark}'")
                ->toBe($origLine, "Line drift detected on landmark: '{$landmark}'")
            ;
        }
    });

    test('STRESS TEST 6: Multi-line parameters with compact trailing ") {}" and method containing inline @var, mutation, and return', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

class CompactTrailingConstructorWithVar
{
    /**
     * @param positive-int $a
     * @param non-empty-string $b
     * @param list<int> $c
     */
    public function __construct(
        public int $a,
        public string $b,
        public array $c = []
    ) {}

    /**
     * @param positive-int $multiplier
     * @return positive-int
     */
    public function compute(int $multiplier): int
    {
        /** @var positive-int $intermediate */
        $intermediate = $this->a * $multiplier;
        $intermediate += 10;

        return $intermediate;
    }
}

$endOfCompactWithVarTest = true;
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_compact_ctor_with_var_and_return.php');

        $origLines = explode("\n", str_replace("\r\n", "\n", $source));
        $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

        expect(\count($transLines))->toBe(\count($origLines));

        $findLineIndex = static function (string $needle, array $lines): int {
            foreach ($lines as $idx => $line) {
                if (str_contains($line, $needle)) {
                    return $idx;
                }
            }

            return -1;
        };

        $landmarks = [
            'class CompactTrailingConstructorWithVar',
            'public function __construct(',
            'public function compute(int $multiplier): int',
            '/** @var positive-int $intermediate */',
            '$this->a * $multiplier',
            '$endOfCompactWithVarTest = true;',
        ];

        foreach ($landmarks as $landmark) {
            $origLine = $findLineIndex($landmark, $origLines);
            $transLine = $findLineIndex($landmark, $transLines);

            expect($transLine)
                ->toBeGreaterThan(-1, "Landmark not found in transformed source: '{$landmark}'")
                ->toBe($origLine, "Line drift detected on landmark: '{$landmark}'")
            ;
        }

        $origVarAssignLine = $findLineIndex('$this->a * $multiplier', $origLines);
        $transVarAssignLine = $findLineIndex('$this->a * $multiplier', $transLines);
        expect($transVarAssignLine)->toBe($origVarAssignLine, 'Line drift detected on variable assignment')
            ->and($transLines[$transVarAssignLine])->toContain('RuntimeTypeChecker::checkVariable')
        ;

        $origMutationLine = $findLineIndex('$intermediate += 10;', $origLines);
        $transMutationLine = $findLineIndex('$intermediate + 10', $transLines);
        expect($transMutationLine)->toBe($origMutationLine, 'Line drift detected on compound assignment mutation')
            ->and($transLines[$transMutationLine])->toContain('RuntimeTypeChecker::checkVariable')
        ;

        $origReturnLine = $findLineIndex('return $intermediate;', $origLines);
        $transReturnLine = $findLineIndex('RuntimeTypeChecker::checkReturn', $transLines);
        expect($transReturnLine)->toBe($origReturnLine, 'Line drift detected on return statement check')
            ->and($transLines[$transReturnLine])->toContain('$intermediate')
        ;
    });

    describe('Unset Statement Line Number Preservation', function () {
        test('preserves exact line numbers when injecting unset guards across comments, closures, properties, and hoisted targets', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

class UnsetDriftClassFixture
{
    /**
     * @var array{id: positive-int, name: non-empty-string}
     */
    public array $user = ['id' => 1, 'name' => 'Alice'];

    /**
     * @var list<positive-int>
     */
    public static array $scores = [10, 20, 30];

    public function mutate(): void
    {
        /** @var array{status: 'paid', amount: positive-int} $receipt */
        $receipt = ['status' => 'paid', 'amount' => 100];

        // Trailing comment right before unset
        unset($receipt['amount']);

        unset($this->user['name']);
        unset(self::$scores[0]);

        $fn = function () use (&$receipt): void {
            unset($receipt['status']);
        };

        $landmarkAfterClosure = true;
    }
}

$factory = new class () {
    /**
     * @var list<int>
     */
    public array $items = [1, 2, 3];

    public function next(): self
    {
        return $this;
    }
};

$idx = 0;
unset($factory->next()->items[$idx++]);

$finalLandmark = 'exact_final_line';
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_unset_drift_comprehensive.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines))
                ->and($transformed)->toContain('// Trailing comment right before unset')
                ->and($transformed)->toContain('RuntimeTypeChecker::checkMemberUnset')
                ->and($transformed)->toContain('RuntimeTypeChecker::checkPropertyMemberUnset')
                ->and($transformed)->toContain('$__typephpTgt0 = $factory->next()')
            ;

            $findLineIndex = static function (string $needle, array $lines): int {
                foreach ($lines as $idx => $line) {
                    if (str_contains($line, $needle)) {
                        return $idx;
                    }
                }

                return -1;
            };

            $landmarks = [
                "unset(\$receipt['amount']);",
                "unset(\$this->user['name']);",
                'unset(self::$scores[0]);',
                "unset(\$receipt['status']);",
                '$landmarkAfterClosure = true;',
                "\$finalLandmark = 'exact_final_line';",
            ];

            foreach ($landmarks as $landmark) {
                $origIdx = $findLineIndex($landmark, $origLines);
                $transIdx = $findLineIndex($landmark, $transLines);

                expect($origIdx)->toBeGreaterThan(-1, "Missing original landmark: {$landmark}")
                    ->and($transIdx)->toBe($origIdx, "Line drift detected on landmark: {$landmark}")
                ;
            }

            $origHoistedIdx = $findLineIndex('unset($factory->next()->items[$idx++]);', $origLines);
            $transHoistedIdx = $findLineIndex('unset($__typephpTgt0->items[$__typephpTgt1]);', $transLines);

            expect($origHoistedIdx)->toBeGreaterThan(-1)
                ->and($transHoistedIdx)->toBe($origHoistedIdx)
            ;
        });

        test('preserves exact line numbers on CRLF (\r\n) files with unset injections', function () {
            $source = "<?php\r\n"
                . "\r\n"
                . "declare(strict_types=1);\r\n"
                . "\r\n"
                . "/** @var array{status: 'paid', amount: positive-int} \$receipt */\r\n"
                . "\$receipt = ['status' => 'paid', 'amount' => 100];\r\n"
                . "\r\n"
                . "unset(\$receipt['amount']);\r\n"
                . "\r\n"
                . "\$crlfLandmark = true;\r\n";

            $transformed = StreamWrapper::transformSource($source, 'test_unset_crlf_drift.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines));

            $origIdx = array_search('$crlfLandmark = true;', array_map('trim', $origLines), true);
            $transIdx = array_search('$crlfLandmark = true;', array_map('trim', $transLines), true);

            expect($transIdx)->toBe($origIdx)
                ->and($origIdx)->toBe(9)
            ;
        });

        test('points TypeError::getLine() to the exact unset statement line at runtime', function () {
            $sysTemp = realpath(sys_get_temp_dir());
            $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
            $tempDir = $baseTemp . '/typephp_unset_line_' . uniqid();
            mkdir($tempDir, 0777, true);

            $canonicalDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
            $scriptPath = $canonicalDir . '/unset_line_check.php';

            $code = <<<'PHP'
<?php

declare(strict_types=1);

class UnsetLineCheckFixture
{
    /**
     * @var array{id: positive-int, name: non-empty-string}
     */
    public array $user = ['id' => 1, 'name' => 'Alice'];
}

function triggerUnsetLocalLineError(): void
{
    /** @var array{status: 'paid', amount: positive-int} $receipt */
    $receipt = ['status' => 'paid', 'amount' => 100];

    unset($receipt['amount']);
}

function triggerUnsetPropLineError(): void
{
    $box = new UnsetLineCheckFixture();

    unset($box->user['name']);
}
PHP;

            file_put_contents($scriptPath, $code);

            try {
                Config::set([
                    'include' => [
                        $canonicalDir . '/**',
                    ],
                    'exclude' => [
                        'vendor/**',
                    ],
                ]);
                StreamWrapper::register();

                require $scriptPath;

                $localLine = null;

                try {
                    triggerUnsetLocalLineError();
                } catch (TypePHP\Exception\TypeError $e) {
                    $localLine = $e->getLine();
                }

                $propLine = null;

                try {
                    triggerUnsetPropLineError();
                } catch (TypePHP\Exception\TypeError $e) {
                    $propLine = $e->getLine();
                }

                expect($localLine)->toBe(18)
                    ->and($propLine)->toBe(25)
                ;
            } finally {
                Config::reset();
                if (file_exists($scriptPath)) {
                    @unlink($scriptPath);
                }
                if (is_dir($tempDir)) {
                    @rmdir($tempDir);
                }
            }
        });

        test('preserves valid PHP and exact line numbers when an inline // comment precedes an unset guard', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

function inlineCommentBeforeUnset(): void
{
    /** @var array{status: 'paid', amount: positive-int} $receipt */
    $receipt = ['status' => 'paid', 'amount' => 100]; // Inline trailing comment
    unset($receipt['amount']);

    $afterUnset = true;
}
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_unset_inline_comment_drift.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines))
                ->and($transformed)->toContain('RuntimeTypeChecker::checkMemberUnset')
                ->and(PhpToken::tokenize($transformed))->toBeArray()
            ;

            $findLineIndex = static function (string $needle, array $lines): int {
                foreach ($lines as $idx => $line) {
                    if (str_contains($line, $needle)) {
                        return $idx;
                    }
                }

                return -1;
            };

            $origUnsetIdx = $findLineIndex("unset(\$receipt['amount']);", $origLines);
            $transUnsetIdx = $findLineIndex("unset(\$receipt['amount']);", $transLines);

            $origAfterIdx = $findLineIndex('$afterUnset = true;', $origLines);
            $transAfterIdx = $findLineIndex('$afterUnset = true;', $transLines);

            expect($origUnsetIdx)->toBeGreaterThan(-1)
                ->and($transUnsetIdx)->toBe($origUnsetIdx)
                ->and($origAfterIdx)->toBeGreaterThan(-1)
                ->and($transAfterIdx)->toBe($origAfterIdx)
            ;
        });

        test('preserves exact internal line numbers for multi-line generic constructor calls with multiple arguments', function () {
            $source = <<<'PHP'
<?php

/**
 * @template T
 * @template U
 */
class Pair
{
    /**
     * @param T $first
     * @param U $second
     */
    public function __construct(
        public mixed $first,
        public mixed $second
    ) {}
}

/**
 * @var Pair<int, int>
 */
$pair = new Pair(1, 1);

/**
 * @var Pair<int, string>
 */
$pair = new Pair(
    1,
    2,
);

$afterMultiLinePair = true;
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_multiline_generic_pair.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines));

            $findLineIndex = static function (string $needle, array $lines): int {
                foreach ($lines as $idx => $line) {
                    if (str_contains($line, $needle)) {
                        return $idx;
                    }
                }

                return -1;
            };

            expect($findLineIndex('public function __construct(', $transLines))
                ->toBe($findLineIndex('public function __construct(', $origLines))
            ;
            expect($findLineIndex('@var Pair<int, int>', $transLines))
                ->toBe($findLineIndex('@var Pair<int, int>', $origLines))
            ;
            expect($findLineIndex('$pair = new Pair(1, 1);', $origLines))->toBe(21);
            expect($transLines[21])->toContain("withPendingGeneric('Pair<int, int>'");
            expect($findLineIndex('@var Pair<int, string>', $transLines))
                ->toBe($findLineIndex('@var Pair<int, string>', $origLines))
            ;
            expect($transLines[26])->toContain("withPendingGeneric('Pair<int, string>'");
            expect(trim($transLines[27]))->toBe('1,');
            expect(trim($transLines[28]))->toBe('2');
            expect($transLines[29])->toStartWith('),');
            expect($findLineIndex('$afterMultiLinePair = true;', $transLines))
                ->toBe($findLineIndex('$afterMultiLinePair = true;', $origLines))
            ;
        });
    });

    describe('Direct Closure & ArrowFunction Line Number Preservation', function () {
        test('preserves exact line numbers across single-line empty, multi-line empty, multi-line body, arg, and arrow closures', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * Multi-line docblock above single-line empty closure
 *
 * @param positive-int $x
 */
$singleLineEmpty = function (int $x): void {};

/**
 * Multi-line empty closure
 *
 * @param non-empty-string $s
 */
$multiLineEmpty = function (string $s): void
{
};

/**
 * Standard closure with multi-line array return and trailing comment
 *
 * @param positive-int $id
 * @return array<string, positive-int>
 */
$standardClosure = function (int $id): array {
    $val = $id;
    // Trailing comment before return
    return [
        'id' => $val,
        'next' => $val + 1,
    ];
};

$mapped = array_map(
    /**
     * @param positive-int $n
     * @return array<string, positive-int>
     */
    fn (int $n): array => [
        'value' => $n,
        'double' => $n * 2,
    ],
    [1, 2]
);

/**
 * @param positive-int $n
 * @return positive-int
 */
$inlineArrow = fn (int $n): int => $n + 1;

$finalClosureLandmark = 'exact_line_check';
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_closure_line_drift.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines))
                ->and($transformed)->toContain('RuntimeTypeChecker::setupClosureScope')
                ->and($transformed)->toContain('RuntimeTypeChecker::checkClosureReturn')
                ->and(PhpToken::tokenize($transformed))->toBeArray()
            ;

            $findLineIndex = static function (string $needle, array $lines): int {
                foreach ($lines as $idx => $line) {
                    if (str_contains($line, $needle)) {
                        return $idx;
                    }
                }

                return -1;
            };

            $landmarks = [
                '$singleLineEmpty = function (int $x): void {',
                '$multiLineEmpty = function (string $s): void',
                '$standardClosure = function (int $id): array {',
                '$val = $id;',
                "'id' => \$val,",
                '$mapped = array_map(',
                "'value' => \$n,",
                '$inlineArrow = fn (int $n): int =>',
                "\$finalClosureLandmark = 'exact_line_check';",
            ];

            foreach ($landmarks as $landmark) {
                $origIdx = $findLineIndex($landmark, $origLines);
                $transIdx = $findLineIndex($landmark, $transLines);

                expect($origIdx)->toBeGreaterThan(-1, "Missing original landmark: {$landmark}")
                    ->and($transIdx)->toBe($origIdx, "Line drift detected on landmark: {$landmark}")
                ;
            }
        });

        test('preserves exact line numbers on CRLF (\r\n) files with multi-line Closure and ArrowFunction docblocks', function () {
            $source = "<?php\r\n"
                . "\r\n"
                . "declare(strict_types=1);\r\n"
                . "\r\n"
                . "/**\r\n"
                . " * @param positive-int \$x\r\n"
                . " * @return positive-int\r\n"
                . " */\r\n"
                . "\$fn = function (int \$x): int {\r\n"
                . "    return \$x;\r\n"
                . "};\r\n"
                . "\r\n"
                . "/**\r\n"
                . " * @param positive-int \$n\r\n"
                . " * @return positive-int\r\n"
                . " */\r\n"
                . "\$arrow = fn (int \$n): int => \$n;\r\n"
                . "\r\n"
                . "\$crlfClosureLandmark = true;\r\n";

            $transformed = StreamWrapper::transformSource($source, 'test_closure_crlf_drift.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines));

            $origIdx = array_search('$crlfClosureLandmark = true;', array_map('trim', $origLines), true);
            $transIdx = array_search('$crlfClosureLandmark = true;', array_map('trim', $transLines), true);

            expect($transIdx)->toBe($origIdx)
                ->and($origIdx)->toBe(18)
            ;
        });

        test('points TypeError::getLine() to exact call site and return lines for Closure and ArrowFunction at runtime', function () {
            $sysTemp = realpath(sys_get_temp_dir());
            $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
            $tempDir = $baseTemp . '/typephp_closure_line_' . uniqid();
            mkdir($tempDir, 0777, true);

            $canonicalDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
            $scriptPath = $canonicalDir . '/closure_line_check.php';

            $code = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @param positive-int $id
 * @return array<string, positive-int>
 */
$closure = function (int $id, bool $badReturn = false): array {
    return [
        'id' => $badReturn ? -1 : $id,
    ];
};

/**
 * @param positive-int $n
 * @return positive-int
 */
$arrow = fn (int $n, int $delta = 0): int => $n + $delta;

$lines = [];

try {
    $closure(-5);
} catch (TypePHP\Exception\TypeError $e) {
    $lines['closure_param'] = $e->getLine();
}

try {
    $closure(5, true);
} catch (TypePHP\Exception\TypeError $e) {
    $lines['closure_return'] = $e->getLine();
}

try {
    $arrow(-5);
} catch (TypePHP\Exception\TypeError $e) {
    $lines['arrow_param'] = $e->getLine();
}

try {
    $arrow(5, -10);
} catch (TypePHP\Exception\TypeError $e) {
    $lines['arrow_return'] = $e->getLine();
}

return $lines;
PHP;

            file_put_contents($scriptPath, $code);

            try {
                Config::set([
                    'include' => [
                        $canonicalDir . '/**',
                    ],
                    'exclude' => [
                        'vendor/**',
                    ],
                ]);
                StreamWrapper::register();

                /** @var array<string, int> $lines */
                $lines = require $scriptPath;

                expect($lines['closure_param'] ?? null)->toBe(24)
                    ->and($lines['closure_return'] ?? null)->toBe(10)
                    ->and($lines['arrow_param'] ?? null)->toBe(36)
                    ->and($lines['arrow_return'] ?? null)->toBe(19)
                ;
            } finally {
                Config::reset();
                if (file_exists($scriptPath)) {
                    @unlink($scriptPath);
                }
                if (is_dir($tempDir)) {
                    @rmdir($tempDir);
                }
            }
        });
    });

    describe('Hoisted Return Expression Line Number & Heredoc Preservation', function () {
        test('preserves exact line numbers when multi-line return expressions are hoisted for @param-out, by-ref @param, @self-out, and by-ref returns', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

class HoistedReturnDriftFixture
{
    /**
     * @param positive-int &$count
     * @return array<string, list<string>>
     */
    public function multiLineReturnWithByRefParam(int &$count): array
    {
        $count += 1;

        return [
            'title' => ['required', 'string'],
            'body' => ['required'],
            'footer' => ['optional'],
        ];
    }

    /**
     * @param mixed &$out
     * @param-out positive-int $out
     * @return non-empty-string
     */
    public function multiLineCallReturnWithParamOut(mixed &$out): string
    {
        $out = 10;

        return implode(
            '-',
            [
                'part1',
                'part2',
            ]
        );
    }

    public function landmarkAfterMethods(): bool
    {
        return true;
    }
}

/**
 * @param positive-int &$counter
 * @return array<string, positive-int>
 */
$closureWithHoistedReturn = function (int &$counter): array {
    $counter += 1;

    return [
        'current' => $counter,
        'next' => $counter + 1,
    ];
};

$finalHoistedLandmark = 'exact_line_preserved';
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_hoisted_return_drift.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines))
                ->and($transformed)->toContain('RuntimeTypeChecker::checkParamOut')
                ->and($transformed)->toContain('RuntimeTypeChecker::checkClosureParamOut')
            ;

            $findLineIndex = static function (string $needle, array $lines): int {
                foreach ($lines as $idx => $line) {
                    if (str_contains($line, $needle)) {
                        return $idx;
                    }
                }

                return -1;
            };

            $landmarks = [
                "'title' => ['required', 'string'],",
                "'footer' => ['optional'],",
                'public function multiLineCallReturnWithParamOut(mixed &$out): string',
                "'part1',",
                "'part2',",
                'public function landmarkAfterMethods(): bool',
                '$closureWithHoistedReturn = function (int &$counter): array {',
                "'current' => \$counter,",
                "'next' => \$counter + 1,",
                "\$finalHoistedLandmark = 'exact_line_preserved';",
            ];

            foreach ($landmarks as $landmark) {
                $origIdx = $findLineIndex($landmark, $origLines);
                $transIdx = $findLineIndex($landmark, $transLines);

                expect($origIdx)->toBeGreaterThan(-1, "Missing original landmark: {$landmark}")
                    ->and($transIdx)->toBe($origIdx, "Line drift detected on landmark: {$landmark}")
                ;
            }
        });

        test('preserves valid syntax and exact line numbers when heredoc and nowdoc return expressions are hoisted for exit checks', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/**
 * @param positive-int &$lines
 * @return non-empty-string
 */
function buildNowdocWithByRef(int &$lines): string
{
    $lines = 2;

    return <<<'NOWDOC'
First line of nowdoc
Second line of nowdoc
NOWDOC;
}

/**
 * @param non-empty-string $name
 * @param mixed &$out
 * @param-out positive-int $out
 * @return non-empty-string
 */
function buildHeredocWithParamOut(string $name, mixed &$out): string
{
    $out = 5;

    return <<<HEREDOC
Hello {$name}
Welcome aboard
HEREDOC;
}

$afterHeredocLandmark = true;
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_hoisted_heredoc_drift.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines))
                ->and(PhpToken::tokenize($transformed))->toBeArray()
            ;

            $findLineIndex = static function (string $needle, array $lines): int {
                foreach ($lines as $idx => $line) {
                    if (str_contains($line, $needle)) {
                        return $idx;
                    }
                }

                return -1;
            };

            $landmarks = [
                'First line of nowdoc',
                'Second line of nowdoc',
                'function buildHeredocWithParamOut(string $name, mixed &$out): string',
                'Hello {$name}',
                'Welcome aboard',
                '$afterHeredocLandmark = true;',
            ];

            foreach ($landmarks as $landmark) {
                $origIdx = $findLineIndex($landmark, $origLines);
                $transIdx = $findLineIndex($landmark, $transLines);

                expect($origIdx)->toBeGreaterThan(-1, "Missing original landmark: {$landmark}")
                    ->and($transIdx)->toBe($origIdx, "Line drift detected on landmark: {$landmark}")
                ;
            }
        });

        test('points TypeError::getLine() to exact return statement start line when hoisted multi-line return fails @return contract', function () {
            $sysTemp = realpath(sys_get_temp_dir());
            $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
            $tempDir = $baseTemp . '/typephp_hoisted_return_' . uniqid();
            mkdir($tempDir, 0777, true);

            $canonicalDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
            $scriptPath = $canonicalDir . '/hoisted_return_line_test.php';

            $code = <<<'PHP'
<?php

declare(strict_types=1);

class HoistedReturnErrorLineFixture
{
    /**
     * @param positive-int &$count
     * @return array<string, list<int>>
     */
    public function badRules(int &$count): array
    {
        $count += 1;

        return [
            'title' => ['not-an-int'],
        ];
    }
}

$c = 1;
(new HoistedReturnErrorLineFixture())->badRules($c);
PHP;

            file_put_contents($scriptPath, $code);

            try {
                Config::set([
                    'include' => [
                        $canonicalDir . '/**',
                    ],
                    'exclude' => [
                        'vendor/**',
                    ],
                ]);
                StreamWrapper::register();

                require $scriptPath;
                $caughtLine = null;
            } catch (TypePHP\Exception\TypeError $e) {
                $caughtLine = $e->getLine();
            } finally {
                Config::reset();
                if (file_exists($scriptPath)) {
                    @unlink($scriptPath);
                }
                if (is_dir($tempDir)) {
                    @rmdir($tempDir);
                }
            }

            expect($caughtLine)->toBe(15);
        });
    });

    describe('Single-Line Non-Empty Block Line-Drift Preservation', function () {
        test('preserves exact line numbers when instrumenting single-line non-empty methods and functions', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/** @template E */
class SingleLineMethodDrift
{
    /** @param list<E> $items */
    public function __construct(public array $items = []) {}

    /** @param E $item */
    public function add(mixed $item): void { $this->items[] = $item; }

    /** @param Closure(E): string $fn */
    public function run(Closure $fn): void { $fn($this->items[0]); }

    public function afterSingleLineMethods(): int
    {
        $marker = __LINE__;

        return $marker;
    }
}

/** @param positive-int $n */
function singleLineStandaloneFn(int $n): int { return $n * 2; }

$finalMarker = __LINE__;
PHP;

            $transformed = StreamWrapper::transformSource($source);

            expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                ->and(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ;

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            foreach (['        $marker = __LINE__;', '$finalMarker = __LINE__;'] as $anchor) {
                $idx = array_search($anchor, $origLines, true);
                expect($idx)->not()->toBeFalse()
                    ->and($transLines[$idx])->toContain(trim($anchor))
                ;
            }
        });

        test('preserves exact line numbers with both prepended and appended checks in a single-line method', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/** @template TState of 'init'|'ready' */
class SingleLineSelfOutDrift
{
    public int $val = 0;

    /**
     * @param positive-int $v
     * @self-out self<'ready'>
     */
    public function ready(int $v): void { $this->val = $v; }

    public function markerAfter(): int
    {
        return __LINE__;
    }
}
PHP;

            $transformed = StreamWrapper::transformSource($source);

            expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                ->and(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ;

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));
            $idx = array_search('        return __LINE__;', $origLines, true);

            expect($idx)->not()->toBeFalse()
                ->and($transLines[$idx])->toContain('__LINE__')
            ;
        });

        test('preserves exact line numbers for single-line blocks with unset checks and @template-bind calls', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/** @template E */
class SingleLineTemplateBindDrift
{
    /** @param list<E> $items */
    public function __construct(public array $items = []) {}

    /** @param E $item */
    public function add(mixed $item): void { $this->items[] = $item; }

    /**
     * @template R
     * @param Closure(E): R $fn
     * @return self<R>
     */
    public function map(Closure $fn): self
    {
        $out = [];
        foreach ($this->items as $item) {
            $out[] = $fn($item);
        }

        return new self($out);
    }
}

/** @var array{a: int} $shape */
$shape = ['a' => 1];
if (isset($shape['a'])) { unset($shape['a']); }

$box = new SingleLineTemplateBindDrift([1]);
$box->
    /** @template-bind <non-empty-string> */
    map(fn (int $n): string => '');
PHP;

            $transformed = StreamWrapper::transformSource($source);

            expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                ->and(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ;

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            foreach (
                [
                    ['            $out[] = $fn($item);', '            $out[] = $fn($item);'],
                    ["    map(fn (int \$n): string => '');", "map(fn (int \$n): string => '')"],
                ] as [$anchor, $expected]
            ) {
                $idx = array_search($anchor, $origLines, true);
                expect($idx)->not()->toBeFalse()
                    ->and($transLines[$idx])->toContain($expected)
                ;
            }
        });
    });

    describe('Internal Stub Call Line Number Preservation', function () {
        $createInternalStubFixture = static function (): array {
            $sysTemp = realpath(sys_get_temp_dir());
            $baseTemp = str_replace('\\', '/', $sysTemp !== false ? $sysTemp : sys_get_temp_dir());
            $tempDir = $baseTemp . '/typephp_stub_drift_' . uniqid();
            mkdir($tempDir, 0777, true);

            $canonicalDir = str_replace('\\', '/', realpath($tempDir) ?: $tempDir);
            $stubPath = $canonicalDir . '/internal.stub.php';

            $stubCode = <<<'PHP'
<?php

/**
 * @template TKey
 * @template TValue
 * @template TResult
 * @param (callable(TValue): TResult)|null $callback
 * @param array<TKey, TValue> $array
 * @return array<TKey, TResult>
 */
function array_map(?callable $callback, array $array, array ...$arrays): array {}

/**
 * @template TKey
 * @template TValue
 * @param array<TKey, TValue> $array
 * @param (callable(TValue): bool)|null $callback
 * @return array<TKey, TValue>
 */
function array_filter(array $array, ?callable $callback = null, int $mode = 0): array {}

/**
 * @template T
 * @param array<int|string, T> &$array
 * @param callable(T, T): int $callback
 * @param-out list<T> $array
 */
function usort(array &$array, callable $callback): true {}

/**
 * @template TValue
 */
class SplStack
{
    /** @param TValue $value */
    public function push(mixed $value): void {}
}

/**
 * @template TValue
 */
class SplFixedArray
{
    /**
     * @template T
     * @param array<int, T> $array
     * @return SplFixedArray<T>
     */
    public static function fromArray(array $array, bool $preserveKeys = true): SplFixedArray {}
}

/**
 * @template TKey of array-key
 * @template TValue
 */
class ArrayObject
{
    /**
     * @param array<TKey, TValue> $array
     */
    public function __construct(array|object $array = [], int $flags = 0, string $iteratorClass = ArrayIterator::class) {}
}
PHP;

            file_put_contents($stubPath, $stubCode);

            return [$tempDir, $canonicalDir, $stubPath];
        };

        $cleanupFixture = static function (string $tempDir): void {
            Config::reset();
            if (is_dir($tempDir)) {
                foreach (glob($tempDir . '/*') ?: [] as $f) {
                    @unlink($f);
                }
                @rmdir($tempDir);
            }
        };

        test('preserves exact line numbers for multi-line stubbed array_map with @template-bind (repro)', function () use ($createInternalStubFixture, $cleanupFixture) {
            [$tempDir,, $stubPath] = $createInternalStubFixture();

            try {
                Config::set(['stubs' => [$stubPath]]);

                $source = <<<'PHP'
<?php

declare(strict_types=1);

/** @template-bind <object, int, int> */
array_map(
    fn (int $n): int => $n,
    ['a' => 1]
);

$afterCall = __LINE__;
PHP;

                $transformed = StreamWrapper::transformSource($source, 'test_stub_array_map_repro.php');

                $origLines = explode("\n", str_replace("\r\n", "\n", $source));
                $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

                expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                    ->and(\count($transLines))->toBe(\count($origLines))
                    ->and($transLines[4])->toContain('/** @template-bind <object, int, int> */')
                    ->and($transLines[5])->toContain("callInternalStubFunction('array_map'")
                    ->and(trim($transLines[6]))->toBe('fn (int $n): int => $n,')
                    ->and(trim($transLines[7]))->toBe("['a' => 1]")
                    ->and(trim($transLines[8]))->toBe('));')
                    ->and(trim($transLines[10]))->toBe('$afterCall = __LINE__;')
                ;
            } finally {
                $cleanupFixture($tempDir);
            }
        });

        test('preserves exact line numbers for nested stubbed calls, comments with blank lines, and annotated closures inside args', function () use ($createInternalStubFixture, $cleanupFixture) {
            [$tempDir,, $stubPath] = $createInternalStubFixture();

            try {
                Config::set(['stubs' => [$stubPath]]);

                $source = <<<'PHP'
<?php

declare(strict_types=1);

$result = array_map(
    /**
     * @param positive-int $n
     * @return positive-int
     */
    function (int $n): int {
        return $n * 2;
    }, // trailing inline comment

    array_filter(
        [1, 2, 3],
        fn (int $n): bool => $n > 1
    )
);

$landmarkAfterNested = __LINE__;
PHP;

                $transformed = StreamWrapper::transformSource($source, 'test_stub_nested_calls.php');

                $origLines = explode("\n", str_replace("\r\n", "\n", $source));
                $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

                expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                    ->and(\count($transLines))->toBe(\count($origLines))
                    ->and($transLines[4])->toContain("callInternalStubFunction('array_map'")
                    ->and($transLines[9])->toContain('function (int $n): int {')
                    ->and($transLines[10])->toContain('$n * 2')
                    ->and($transLines[11])->toContain('// trailing inline comment')
                    ->and($transLines[13])->toContain("callInternalStubFunction('array_filter'")
                    ->and(trim($transLines[14]))->toBe('[1, 2, 3],')
                    ->and(trim($transLines[15]))->toBe('fn (int $n): bool => $n > 1')
                    ->and(trim($transLines[16]))->toBe(')')
                    ->and(trim($transLines[17]))->toBe(');')
                    ->and(trim($transLines[19]))->toBe('$landmarkAfterNested = __LINE__;')
                ;
            } finally {
                $cleanupFixture($tempDir);
            }
        });

        test('preserves exact line numbers for multi-line stubbed by-ref function calls (usort)', function () use ($createInternalStubFixture, $cleanupFixture) {
            [$tempDir,, $stubPath] = $createInternalStubFixture();

            try {
                Config::set(['stubs' => [$stubPath]]);

                $source = <<<'PHP'
<?php

declare(strict_types=1);

$items = [3, 1, 2];

usort(
    $items,
    // comparator comment
    fn (int $a, int $b): int => $a <=> $b
);

$afterUsort = __LINE__;
PHP;

                $transformed = StreamWrapper::transformSource($source, 'test_stub_usort_drift.php');

                $origLines = explode("\n", str_replace("\r\n", "\n", $source));
                $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

                expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                    ->and(\count($transLines))->toBe(\count($origLines))
                    ->and($transLines[6])->toContain('finishInternalStubByRefFunction')
                    ->and(trim($transLines[7]))->toBe('$items,')
                    ->and(trim($transLines[8]))->toBe('// comparator comment')
                    ->and($transLines[9])->toContain('fn (int $a, int $b): int => $a <=> $b')
                    ->and(trim($transLines[10]))->toBe(');')
                    ->and(trim($transLines[12]))->toBe('$afterUsort = __LINE__;')
                ;
            } finally {
                $cleanupFixture($tempDir);
            }
        });

        test('preserves exact line numbers for multi-line stubbed constructor, method, nullsafe method, and static method calls', function () use ($createInternalStubFixture, $cleanupFixture) {
            [$tempDir,, $stubPath] = $createInternalStubFixture();

            try {
                Config::set(['stubs' => [$stubPath]]);

                $source = <<<'PHP'
<?php

declare(strict_types=1);

$ao = new ArrayObject(
    ['a' => 1],
    ArrayObject::ARRAY_AS_PROPS
);

$stack = new SplStack();
$stack
    ->push(
        42
    );

$maybeStack = $stack;
$maybeStack
    ?->push(
        99
    );

$fixed = SplFixedArray::fromArray(
    [1, 2, 3],
    true
);

$finalStubLandmark = __LINE__;
PHP;

                $transformed = StreamWrapper::transformSource($source, 'test_stub_oop_drift.php');

                $origLines = explode("\n", str_replace("\r\n", "\n", $source));
                $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

                expect(StreamWrapper::getParser()->parse($transformed))->not()->toBeNull()
                    ->and(\count($transLines))->toBe(\count($origLines))
                    ->and($transLines[4])->toContain("constructInternalStub('ArrayObject'")
                    ->and(trim($transLines[5]))->toBe("['a' => 1],")
                    ->and(trim($transLines[6]))->toBe('ArrayObject::ARRAY_AS_PROPS')
                    ->and(trim($transLines[7]))->toBe(');')
                    ->and(trim($transLines[12]))->toBe('42')
                    ->and(trim($transLines[13]))->toBe(');')
                    ->and(trim($transLines[18]))->toBe('99')
                    ->and(trim($transLines[19]))->toBe(');')
                    ->and($transLines[21])->toContain('callInternalStubStaticMethod(SplFixedArray::class')
                    ->and(trim($transLines[22]))->toBe('[1, 2, 3],')
                    ->and(trim($transLines[23]))->toBe('true')
                    ->and(trim($transLines[24]))->toBe(');')
                    ->and(trim($transLines[26]))->toBe('$finalStubLandmark = __LINE__;')
                ;
            } finally {
                $cleanupFixture($tempDir);
            }
        });

        test('preserves exact runtime __LINE__ and TypeError::getLine() after a multi-line stubbed array_map call', function () use ($createInternalStubFixture, $cleanupFixture) {
            [$tempDir, $canonicalDir, $stubPath] = $createInternalStubFixture();
            $scriptPath = $canonicalDir . '/stub_runtime_line_check.php';

            $code = <<<'PHP'
<?php

declare(strict_types=1);

/** @template-bind <string, int, int> */
$mapped = array_map(
    fn (int $n): int => $n + 1,
    ['a' => 1]
);

$afterLine = __LINE__;

/** @template-bind <object, int, int> */
array_map(
    fn (int $n): int => $n,
    ['a' => 1]
);
PHP;

            file_put_contents($scriptPath, $code);

            try {
                Config::set([
                    'include' => [$canonicalDir . '/**'],
                    'exclude' => ['vendor/**'],
                    'stubs' => [$stubPath],
                ]);
                StreamWrapper::register();

                $caughtLine = null;

                try {
                    require $scriptPath;
                } catch (TypePHP\Exception\TypeError $e) {
                    $caughtLine = $e->getLine();
                }

                $expectedCallLine = \PHP_VERSION_ID >= 80200 ? 14 : 16;

                expect($afterLine ?? null)->toBe(11)
                    ->and($caughtLine)->toBe($expectedCallLine)
                ;
            } finally {
                $cleanupFixture($tempDir);
            }
        });
    });
});
