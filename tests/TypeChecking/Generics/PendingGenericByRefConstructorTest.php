<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\Generics;

use RuntimeException;
use TypePHP\Exception\TypeError;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\TypePHP;

/**
 * @template T
 */
final class RefGenericBox
{
    /**
     * @var T
     */
    public mixed $slot;

    /**
     * @param T &$ref
     */
    public function __construct(mixed &$ref, mixed $replacement = null)
    {
        if ($replacement !== null) {
            $ref = $replacement;
        }

        $this->slot = &$ref;
    }

    /**
     * @return T
     */
    public function get(): mixed
    {
        return $this->slot;
    }
}

/**
 * @template T
 */
final class OutParamRefGenericBox
{
    /**
     * @param T $value
     * @param mixed &$out
     *
     * @param-out positive-int $out
     */
    public function __construct(public mixed $value, mixed &$out, int $assignedOut)
    {
        $out = $assignedOut;
    }
}

/**
 * @template T
 */
final class NamedArgGenericBox
{
    /**
     * @param T $value
     */
    public function __construct(
        public string $file,
        public string $factory,
        public string $typeString,
        public mixed $value,
    ) {
    }
}

/**
 * @template T
 */
final class NamedRefGenericBox
{
    /**
     * @param T &$file
     */
    public function __construct(mixed &$file, mixed $next)
    {
        $file = $next;
    }
}

final class ReadonlyArgHolder
{
    public function __construct(public readonly int $id)
    {
    }
}

/**
 * @template T
 */
final class ValueOnlyGenericBox
{
    /**
     * @param T $value
     */
    public function __construct(public mixed $value)
    {
    }
}

final class MutableRefTarget
{
    public int $prop = 10;

    public static int $staticProp = 20;
}

/**
 * @template T
 */
final class NestedRefGenericBox
{
    /**
     * @param T $value
     */
    public function __construct(
        public mixed $value,
        int &$counter,
        public ?self $child = null,
    ) {
        $counter++;
    }
}

/**
 * @template T
 */
final class ThrowingRefGenericBox
{
    /**
     * @param T &$ref
     */
    public function __construct(mixed &$ref)
    {
        $ref = 999;

        throw new RuntimeException('ctor boom');
    }
}

afterEach(function (): void {
    MutableRefTarget::$staticProp = 20;
    TypePHP::resetConfig();
});

describe('Pending Generic Instantiation with By-Reference and Named Constructor Arguments', function () {
    describe('1. By-Reference Variable, Property, Array Element & Uninitialized Slot Preservation', function () {
        test('preserves by-ref mutation and live reference aliasing without PHP warnings', function () {
            $warnings = [];
            set_error_handler(static function (int $errno, string $errstr) use (&$warnings): bool {
                $warnings[] = $errstr;

                return true;
            });

            try {
                $x = 10;
                /** @var RefGenericBox<int> $box */
                $box = new RefGenericBox($x, 25);

                expect($x)->toBe(25)
                    ->and($box->get())->toBe(25)
                    ->and(TypePHP::getGenericType($box, 'T'))->toBe('int')
                ;

                // Live alias check: mutating $x must reflect in $box->slot
                $x = 40;
                expect($box->get())->toBe(40);
            } finally {
                restore_error_handler();
            }

            expect($warnings)->toBe([]);
        });

        test('enforces pending generic type on by-ref parameter and pops pending stack immediately on TypeError', function () {
            $bad = 'not_an_int';
            $caught = false;

            try {
                /** @var RefGenericBox<int> $box */
                $box = new RefGenericBox($bad);
            } catch (TypeError) {
                $caught = true;
                expect(TemplateManager::$hasPendingInstantiations)->toBeFalse();
            }

            expect($caught)->toBeTrue();
        });

        test('preserves by-ref mutations on array elements, object properties, static properties, and uninitialized vars', function () {
            $arr = [10, 20];
            /** @var RefGenericBox<int> $arrBox */
            $arrBox = new RefGenericBox($arr[0], 77);
            expect($arr[0])->toBe(77)
                ->and(TypePHP::getGenericType($arrBox, 'T'))->toBe('int')
            ;

            $target = new MutableRefTarget();
            /** @var RefGenericBox<int> $propBox */
            $propBox = new RefGenericBox($target->prop, 88);
            expect($target->prop)->toBe(88)
                ->and(TypePHP::getGenericType($propBox, 'T'))->toBe('int')
            ;

            /** @var RefGenericBox<int> $staticBox */
            $staticBox = new RefGenericBox(MutableRefTarget::$staticProp, 99);
            expect(MutableRefTarget::$staticProp)->toBe(99)
                ->and(TypePHP::getGenericType($staticBox, 'T'))->toBe('int')
            ;

            /** @var OutParamRefGenericBox<string> $outBox */
            $outBox = new OutParamRefGenericBox('ok', $uninitializedOut, 42);
            expect($uninitializedOut)->toBe(42)
                ->and(TypePHP::getGenericType($outBox, 'T'))->toBe('string')
            ;

            expect(function (): void {
                $badOut = null;
                /** @var OutParamRefGenericBox<string> $badOutBox */
                $badOutBox = new OutParamRefGenericBox('ok', $badOut, -1);
            })->toThrow(TypeError::class);
        });
    });

    describe('2. Named Arguments, Readonly Property Safety, Nesting & Exception Safety', function () {
        test('does not collide with named constructor arguments named file, factory, or typeString', function () {
            /** @var NamedArgGenericBox<int> $box */
            $box = new NamedArgGenericBox(
                file: 'a.txt',
                factory: 'my_factory',
                typeString: 'my_type',
                value: 123
            );

            expect($box->file)->toBe('a.txt')
                ->and($box->factory)->toBe('my_factory')
                ->and($box->typeString)->toBe('my_type')
                ->and($box->value)->toBe(123)
                ->and(TypePHP::getGenericType($box, 'T'))->toBe('int')
            ;

            expect(function (): void {
                /** @var NamedArgGenericBox<int> $bad */
                $bad = new NamedArgGenericBox(
                    file: 'a.txt',
                    factory: 'my_factory',
                    typeString: 'my_type',
                    value: 'wrong'
                );
            })->toThrow(TypeError::class);

            $fileSlot = 5;
            /** @var NamedRefGenericBox<int> $refNamed */
            $refNamed = new NamedRefGenericBox(file: $fileSlot, next: 55);
            expect($fileSlot)->toBe(55)
                ->and(TypePHP::getGenericType($refNamed, 'T'))->toBe('int')
            ;
        });

        test('safely passes readonly properties to by-value generic constructors without taking references', function () {
            $holder = new ReadonlyArgHolder(42);

            /** @var ValueOnlyGenericBox<int> $box */
            $box = new ValueOnlyGenericBox($holder->id);

            expect($box->value)->toBe(42)
                ->and(TypePHP::getGenericType($box, 'T'))->toBe('int')
            ;
        });

        test('does not let nested generic constructor steal outer pending generic when combined with by-ref args', function () {
            $outerCount = 0;
            $innerCount = 0;

            /** @var NestedRefGenericBox<int> $outer */
            $outer = new NestedRefGenericBox(
                42,
                $outerCount,
                new NestedRefGenericBox('child_string', $innerCount)
            );

            expect($outerCount)->toBe(1)
                ->and($innerCount)->toBe(1)
                ->and(TypePHP::getGenericType($outer, 'T'))->toBe('int')
                ->and($outer->child)->not->toBeNull()
                ->and(TypePHP::getGenericType($outer->child, 'T'))->toBe('string')
            ;
        });

        test('pops pending instantiation cleanly when a by-ref generic constructor throws a runtime exception', function () {
            $x = 1;
            $caught = false;

            try {
                /** @var ThrowingRefGenericBox<int> $box */
                $box = new ThrowingRefGenericBox($x);
            } catch (RuntimeException) {
                $caught = true;
                expect(TemplateManager::$hasPendingInstantiations)->toBeFalse();
            }

            expect($caught)->toBeTrue()
                ->and($x)->toBe(999)
            ;
        });

        test('preserves exact line numbers for multi-line by-ref generic constructor calls', function () {
            $source = <<<'PHP'
<?php

declare(strict_types=1);

/** @var RefGenericBox<int> $box */
$box = new RefGenericBox(
    $x,
    42,
);

$afterMultiLineRefBox = true;
PHP;

            $transformed = StreamWrapper::transformSource($source, 'test_multiline_byref_ctor.php');

            $origLines = explode("\n", str_replace("\r\n", "\n", $source));
            $transLines = explode("\n", str_replace("\r\n", "\n", $transformed));

            expect(\count($transLines))->toBe(\count($origLines))
                ->and(trim($transLines[10]))->toBe('$afterMultiLineRefBox = true;')
            ;
        });
    });
});
