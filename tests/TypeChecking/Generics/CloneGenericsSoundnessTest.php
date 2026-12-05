<?php

declare(strict_types=1);

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

/**
 * @template T
 */
final class CloneTestBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }

    /**
     * @param T $value
     */
    public function set(mixed $value): void
    {
        $this->value = $value;
    }
}

/**
 * @template T
 */
final class CloneOuterBox
{
    public ?string $capturedTypeAfterInnerClone = null;

    /**
     * @param T $value
     * @param CloneTestBox<string> $inner
     */
    public function __construct(
        public mixed $value,
        public CloneTestBox $inner,
        public bool $triggerInvalidAfterInnerClone = false,
    ) {
    }

    /**
     * @param T $value
     */
    public function setValue(mixed $value): void
    {
        $this->value = $value;
    }

    public function __clone(): void
    {
        $this->inner = clone $this->inner;
        $this->capturedTypeAfterInnerClone = TypePHP::getGenericType($this);

        if ($this->triggerInvalidAfterInnerClone) {
            $this->setValue('definitely-not-an-int');
        }
    }
}

/**
 * @template T
 */
final class CloneThrowingBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }

    public function __clone(): void
    {
        throw new RuntimeException('Clone aborted');
    }
}

describe('Clone AST Wrapping & Generic Binding Soundness', function () {
    test('clone evaluates impure operand expression exactly once and copies bindings from that instance', function () {
        $calls = 0;

        $makeBox = function () use (&$calls): CloneTestBox {
            $calls++;

            return $calls === 1
                ? new CloneTestBox(42)
                : new CloneTestBox('wrong-second-instance');
        };

        $cloned = clone $makeBox();

        expect($calls)->toBe(1);
        expect(TypePHP::getGenericType($cloned))->toBe('int');

        $cloned->set(99);
        expect($cloned->value)->toBe(99);

        expect(fn () => $cloned->set('invalid-string'))
            ->toThrow(TypeError::class)
        ;
    });

    test('nested clone inside __clone() preserves outer object generic bindings after inner clone completes', function () {
        $outer = new CloneOuterBox(10, new CloneTestBox('inner'));
        $cloned = clone $outer;

        expect($cloned->capturedTypeAfterInnerClone)->toBe('int');
        expect(TypePHP::getGenericType($cloned))->toBe('int');
        expect(TypePHP::getGenericType($cloned->inner))->toBe('string');
    });

    test('nested clone inside __clone() continues enforcing outer generic contracts during __clone()', function () {
        $outer = new CloneOuterBox(10, new CloneTestBox('inner'), triggerInvalidAfterInnerClone: true);

        expect(fn () => clone $outer)
            ->toThrow(TypeError::class, 'Argument $value')
        ;
    });

    test('exception thrown inside __clone() does not leak pending clone source to subsequent instantiations', function () {
        $intBox = new CloneThrowingBox(42);

        expect(fn () => clone $intBox)
            ->toThrow(RuntimeException::class, 'Clone aborted')
        ;

        expect(\TypePHP\Internal\Generics\TemplateManager::$pendingCloneSource)->toBeNull();

        $strBox = new CloneThrowingBox('hello');

        expect($strBox->value)->toBe('hello');
        expect(TypePHP::getGenericType($strBox))->toBe('string');
    });

    test('PHP 8.5 clone($obj, $props) AST transformation evaluates object and properties expressions once', function () {
        $source = <<<'PHP'
<?php

declare(strict_types=1);

$res = clone(makeCloneTarget(), makeCloneProps());
PHP;

        $transformed = StreamWrapper::transformSource($source, __FILE__);

        expect(substr_count($transformed, 'makeCloneTarget()'))->toBe(1);
        expect(substr_count($transformed, 'makeCloneProps()'))->toBe(1);
    });

    test('PHP 8.5 clone($obj, $props) runtime evaluates arguments once, preserves generics, and validates overrides', function () {
        $baseTmp = sys_get_temp_dir() . '/typephp_clone_with_' . uniqid('', true);
        mkdir($baseTmp, 0777, true);
        $realBase = realpath($baseTmp);
        $tmpDir = str_replace('\\', '/', $realBase !== false ? $realBase : $baseTmp);
        $scriptPath = $tmpDir . '/clone_with_runtime.php';

        file_put_contents($scriptPath, <<<'PHP'
<?php

declare(strict_types=1);

use TypePHP\TypePHP;

/**
 * @template T
 */
final class CloneWithRuntimeBox
{
    /**
     * @param T $value
     * @param positive-int $count
     */
    public function __construct(
        public mixed $value,
        public int $count = 1,
    ) {
    }
}

$objCalls = 0;
$propsCalls = 0;

$makeObj = function () use (&$objCalls): CloneWithRuntimeBox {
    $objCalls++;

    return $objCalls === 1
        ? new CloneWithRuntimeBox(10, 5)
        : new CloneWithRuntimeBox('second-wrong', 5);
};

$makeProps = function () use (&$propsCalls): array {
    $propsCalls++;

    return ['count' => 7];
};

$cloned = clone($makeObj(), $makeProps());

return [
    'objCalls' => $objCalls,
    'propsCalls' => $propsCalls,
    'genericType' => TypePHP::getGenericType($cloned),
    'count' => $cloned->count,
    'triggerInvalid' => static fn (): mixed => clone($cloned, ['count' => -3]),
];
PHP);

        $currentIncludes = Config::get()['include'] ?? [];
        $includes = \is_array($currentIncludes) ? $currentIncludes : [];
        $includes[] = $tmpDir . '/**';

        Config::set(['include' => $includes]);

        try {
            /** @var array{objCalls: int, propsCalls: int, genericType: ?string, count: int, triggerInvalid: Closure(): mixed} $result */
            $result = require $scriptPath;

            expect($result['objCalls'])->toBe(1);
            expect($result['propsCalls'])->toBe(1);
            expect($result['genericType'])->toBe('int');
            expect($result['count'])->toBe(7);
            expect($result['triggerInvalid'])->toThrow(TypeError::class, 'positive-int');
        } finally {
            Config::reset();
            @unlink($scriptPath);
            @rmdir($tmpDir);
        }
    })->skip(\PHP_VERSION_ID < 80500, 'Requires PHP 8.5+ clone-with syntax');
});
