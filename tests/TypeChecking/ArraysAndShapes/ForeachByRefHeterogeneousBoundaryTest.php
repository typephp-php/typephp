<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\ArraysAndShapes;

use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;

abstract class ForeachMapBase
{
}

final class ForeachMapSubA extends ForeachMapBase
{
}

final class ForeachMapSubB extends ForeachMapBase
{
}

describe('Foreach By-Reference Post-Loop Boundary Checks on Heterogeneous Containers', function () {
    describe('1. Heterogeneous Shapes, Dependent Maps, Unions & Widened Loop Variables', function () {
        test('enforces post-loop check when foreach by-ref mutates an associative array shape or tuple shape', function () {
            expect(function (): void {
                /** @var array{id: int, name: string} $row */
                $row = ['id' => 1, 'name' => 'Alice'];

                foreach ($row as &$v) {
                    $v = 999;
                }
            })->toThrow(TypeError::class);

            expect(function (): void {
                /** @var list{int, non-empty-string} $tuple */
                $tuple = [1, 'ok'];

                foreach ($tuple as &$item) {
                    $item = 42;
                }
            })->toThrow(TypeError::class);
        });

        test('enforces post-loop check when foreach by-ref mutates a nested array shape member chain', function () {
            expect(function (): void {
                /** @var array{user: array{id: int, name: string}} $data */
                $data = ['user' => ['id' => 1, 'name' => 'Alice']];

                foreach ($data['user'] as &$v) {
                    $v = 123;
                }
            })->toThrow(TypeError::class);
        });

        test('enforces post-loop check when foreach by-ref mutates a class-string-map or key-dependent array', function () {
            expect(function (): void {
                /** @var class-string-map<T of ForeachMapBase, T> $map */
                $map = [
                    ForeachMapSubA::class => new ForeachMapSubA(),
                    ForeachMapSubB::class => new ForeachMapSubB(),
                ];

                $replacement = new ForeachMapSubB();
                foreach ($map as &$instance) {
                    $instance = $replacement;
                }
            })->toThrow(TypeError::class);

            expect(function (): void {
                /** @var array<K of 'num'|'str', (K is 'num' ? int : string)> $dep */
                $dep = ['num' => 1, 'str' => 'hello'];

                foreach ($dep as &$val) {
                    $val = 999;
                }
            })->toThrow(TypeError::class);
        });

        test('enforces post-loop check when foreach by-ref mutates a union of homogeneous lists into a mixed list', function () {
            expect(function (): void {
                /** @var list<int>|list<string> $items */
                $items = [1, 2];

                foreach ($items as $idx => &$v) {
                    if ($idx === 1) {
                        $v = 'now_mixed';
                    }
                }
            })->toThrow(TypeError::class);
        });

        test('enforces post-loop check when explicit @var on foreach widens the loop value variable', function () {
            expect(function (): void {
                /** @var list<positive-int> $nums */
                $nums = [1, 2, 3];

                /** @var int|string $v */
                foreach ($nums as &$v) {
                    $v = 'not_a_positive_int';
                }
            })->toThrow(TypeError::class);
        });
    });

    describe('2. AST Elimination Selective Preservation', function () {
        test('eliminates post-loop boundary check on homogeneous list<T> while keeping it on heterogeneous array shapes', function () {
            $homogeneousSource = <<<'PHP'
<?php
/** @var list<positive-int> $nums */
$nums = [1, 2];
foreach ($nums as &$n) {
    $n = 10;
}
PHP;

            $heterogeneousSource = <<<'PHP'
<?php
/** @var array{a: int, b: string} $row */
$row = ['a' => 1, 'b' => 'hi'];
foreach ($row as &$v) {
    $v = 10;
}
PHP;

            $transHomogeneous = StreamWrapper::transformSource($homogeneousSource, 'test_foreach_homogeneous.php');
            $transHeterogeneous = StreamWrapper::transformSource($heterogeneousSource, 'test_foreach_heterogeneous.php');

            expect($transHomogeneous)->not()->toContain("checkVariable(\$nums, 'list<positive-int>'")
                ->and($transHeterogeneous)->toContain("checkVariable(\$row, 'array{a: int, b: string}'")
            ;
        });
    });
});
