<?php

declare(strict_types=1);

namespace TypePHP\Tests\Internal\Ast;

use RuntimeException;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Io\StreamWrapper;

describe('Trailing Line Comments and Statically Eliminated Returns', function () {
    $executeTransformed = static function (string $transformed): mixed {
        $tmpFile = sys_get_temp_dir() . '/typephp_trailing_comment_' . bin2hex(random_bytes(8)) . '.php';
        file_put_contents($tmpFile, $transformed);

        try {
            return require $tmpFile;
        } finally {
            @unlink($tmpFile);
        }
    };

    test('does not trigger a ParseError or inject an implicit return check when a statically proven return has a trailing // a */ b comment', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

return (new class {
    /** @return non-empty-string|null */
    public function run(): ?string
    {
        $string = 'x';
        return $string; // a */ b
    }
})->run();
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_block_close.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($transformed)->not->toContain('RuntimeTypeChecker::checkReturn')
            ->and($executeTransformed($transformed))->toBe('x')
        ;
    });

    test('does not inject an implicit return check when a statically proven literal return has an inline comment', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

return (new class {
    /**
     * @return int
     */
    public function run(): int
    {
        return 5; // Inline Comment
    }
})->run();
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_literal_return.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($transformed)->not->toContain('RuntimeTypeChecker::checkReturn')
            ->and($executeTransformed($transformed))->toBe(5)
        ;
    });

    test('does not inject an implicit return check when a method ends with throw followed by a trailing // a */ b comment', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

return new class {
    /** @return int */
    public function fail(): int
    {
        throw new \RuntimeException('boom'); // a */ b
    }
};
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_throw.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($transformed)->not->toContain('RuntimeTypeChecker::checkReturn')
        ;

        $instance = $executeTransformed($transformed);

        expect(fn () => $instance->fail())
            ->toThrow(RuntimeException::class, 'boom')
        ;
    });

    test('does not inject implicit return checks on closures or generator closures ending with return and trailing // a */ b comments', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

/** @return int */
$fn = static function (): int {
    return 5; // a */ b
};

/** @return \Generator<int, int, mixed, string> */
$gen = static function (): \Generator {
    yield 1;
    return 'done'; // a */ b
};

$g = $gen();
iterator_to_array($g);

return [$fn(), $g->getReturn()];
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_closures.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($transformed)->not->toContain('RuntimeTypeChecker::checkClosureReturn')
            ->and($transformed)->not->toContain('RuntimeTypeChecker::checkClosureGeneratorReturn')
            ->and($executeTransformed($transformed))->toBe([5, 'done'])
        ;
    });

    test('does not inject an implicit generator return check when a generator method ends with return and a trailing // a */ b comment', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

$obj = new class {
    /** @return \Generator<int, int, mixed, string> */
    public function gen(): \Generator
    {
        yield 1;
        return 'done'; // a */ b
    }
};

$g = $obj->gen();
$items = iterator_to_array($g);

return [$items, $g->getReturn()];
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_generator_method.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($transformed)->not->toContain('RuntimeTypeChecker::checkGeneratorReturn')
            ->and($executeTransformed($transformed))->toBe([[1], 'done'])
        ;
    });

    test('safely escapes */ in line comments when an injected check legitimately follows // a */ b, # a */ b, or //*/', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

return new class {
    /** @param-out non-empty-string $s */
    public function mutateAtEnd(string &$s, string $next): void
    {
        $s = $next; # a */ b
    }

    /** @param-out non-empty-string $s */
    public function mutateBeforeReturn(string &$s, string $next): int
    {
        $s = $next; // a */ b
        return 1;
    }

    /** @return positive-int */
    public function fallthroughAfterIf(bool $flag)
    {
        if ($flag) {
            return 1;
        } //*/
    }
};
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_legitimate_injection.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"));

        $instance = $executeTransformed($transformed);

        $ok = 'init';
        $instance->mutateAtEnd($ok, 'valid');
        expect($ok)->toBe('valid');

        $bad = 'init';
        expect(fn () => $instance->mutateAtEnd($bad, ''))
            ->toThrow(TypeError::class, 'non-empty-string')
        ;

        $ok2 = 'init';
        expect($instance->mutateBeforeReturn($ok2, 'valid'))->toBe(1)
            ->and($ok2)->toBe('valid')
        ;

        $bad2 = 'init';
        expect(fn () => $instance->mutateBeforeReturn($bad2, ''))
            ->toThrow(TypeError::class, 'non-empty-string')
        ;

        expect($instance->fallthroughAfterIf(true))->toBe(1)
            ->and(fn () => $instance->fallthroughAfterIf(false))
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });

    test('still injects an implicit fallthrough return check when a method body contains only a comment', function () use ($executeTransformed) {
        $source = <<<'PHP'
<?php

return new class {
    /** @return positive-int */
    public function missingReturn()
    {
        // a */ b
    }
};
PHP;

        $transformed = StreamWrapper::transformSource($source, 'test_trailing_comment_empty_body.php');

        expect(substr_count($transformed, "\n"))->toBe(substr_count($source, "\n"))
            ->and($transformed)->toContain('RuntimeTypeChecker::checkReturn')
        ;

        $instance = $executeTransformed($transformed);

        expect(fn () => $instance->missingReturn())
            ->toThrow(TypeError::class, 'positive-int')
        ;
    });
});
