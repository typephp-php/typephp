<?php

declare(strict_types=1);

use TypePHP\Internal\Diagnostic\ErrorMessage;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Util\Config;

describe('ViolationCollector Metadata Parsing (extractExpectedAndGiven)', function () {
    beforeEach(function () {
        Config::reset();
        ViolationCollector::reset();
        Config::set(['on_violation' => 'report']);
    });

    afterEach(function () {
        ViolationCollector::reset();
        Config::reset();
    });

    test('preserves multi-argument generic types inside unions when both expected and given contain commas', function () {
        $msg1 = 'Noctud\\Collection\\Map\\HashMap\\HashKeyValueStore::random(): Return value must be of type (Noctud\\Collection\\Map\\SimpleMapEntry<int, (stdClass | int | string | bool | null)> | null), Noctud\\Collection\\Map\\SimpleMapEntry<int, bool> returned';
        ViolationCollector::handle(new ErrorMessage($msg1), 'return', null, __FILE__, 10);

        $msg2 = 'Noctud\\Collection\\Tests\\Map\\StringMap\\Unit\\ImmutableStringMapTest::createCowCollection(): Return value must be of type (Noctud\\Collection\\Collection<string> | Noctud\\Collection\\Map\\Map<(int | string), string>), Noctud\\Collection\\Map\\StringMap\\ImmutableStringMap<string> returned';
        ViolationCollector::handle(new ErrorMessage($msg2), 'return', null, __FILE__, 20);

        $violations = ViolationCollector::getViolations();

        expect($violations)->toHaveCount(2);
        expect($violations[0]->expected)->toBe('(Noctud\\Collection\\Map\\SimpleMapEntry<int, (stdClass | int | string | bool | null)> | null)');
        expect($violations[0]->given)->toBe('Noctud\\Collection\\Map\\SimpleMapEntry<int, bool>');

        expect($violations[1]->expected)->toBe('(Noctud\\Collection\\Collection<string> | Noctud\\Collection\\Map\\Map<(int | string), string>)');
        expect($violations[1]->given)->toBe('Noctud\\Collection\\Map\\StringMap\\ImmutableStringMap<string>');
    });

    test('preserves array shapes, object shapes, callables, and int ranges containing commas', function () {
        ViolationCollector::handle(
            new ErrorMessage('testFn(): Argument $x must be of type (array{a: int, b: string} | object{x: int, y: int}), int (42) given'),
            'parameter',
            null,
            __FILE__,
            30
        );

        ViolationCollector::handle(
            new ErrorMessage("testFn(): Argument \$cb must be of type (callable(int, string): bool | null), string 'hello, world' given"),
            'parameter',
            null,
            __FILE__,
            31
        );

        ViolationCollector::handle(
            new ErrorMessage('testFn(): Argument $n must be of type (int<1, 10> | string), bool (false) given'),
            'parameter',
            null,
            __FILE__,
            32
        );

        $violations = ViolationCollector::getViolations();

        expect($violations)->toHaveCount(3);
        expect($violations[0]->expected)->toBe('(array{a: int, b: string} | object{x: int, y: int})');
        expect($violations[0]->given)->toBe('int (42)');

        expect($violations[1]->expected)->toBe('(callable(int, string): bool | null)');
        expect($violations[1]->given)->toBe("string 'hello, world'");

        expect($violations[2]->expected)->toBe('(int<1, 10> | string)');
        expect($violations[2]->given)->toBe('bool (false)');
    });

    test('preserves quoted literal values containing commas', function () {
        ViolationCollector::handle(
            new ErrorMessage("testFn(): Argument \$a must be literal 'a, b', string 'c, d' given"),
            'parameter',
            null,
            __FILE__,
            40
        );

        ViolationCollector::handle(
            new ErrorMessage("testFn(): Argument \$b must be of type ('a, b' | 'c, d'), string 'x, y' given"),
            'parameter',
            null,
            __FILE__,
            41
        );

        $violations = ViolationCollector::getViolations();

        expect($violations)->toHaveCount(2);
        expect($violations[0]->expected)->toBe("literal 'a, b'");
        expect($violations[0]->given)->toBe("string 'c, d'");

        expect($violations[1]->expected)->toBe("('a, b' | 'c, d')");
        expect($violations[1]->given)->toBe("string 'x, y'");
    });

    test('parses <= and >= range bounds, expects/but messages, and simple types accurately', function () {
        ViolationCollector::handle(
            new ErrorMessage('testFn(): Argument $n must be <= 10, 99 given'),
            'parameter',
            null,
            __FILE__,
            50
        );

        ViolationCollector::handle(
            new ErrorMessage('testFn(): Argument $n must be >= 1, -5 given'),
            'parameter',
            null,
            __FILE__,
            51
        );

        ViolationCollector::handle(
            new ErrorMessage("testFn(): Return value expects Box<invariant 'a, but b'>, but Box<'c, d'> was returned"),
            'return',
            null,
            __FILE__,
            52
        );

        ViolationCollector::handle(
            new ErrorMessage('testFn(): Return value must be of type int, none returned'),
            'return',
            null,
            __FILE__,
            53
        );

        $violations = ViolationCollector::getViolations();

        expect($violations)->toHaveCount(4);
        expect($violations[0]->expected)->toBe('<= 10');
        expect($violations[0]->given)->toBe('99');

        expect($violations[1]->expected)->toBe('>= 1');
        expect($violations[1]->given)->toBe('-5');

        expect($violations[2]->expected)->toBe("Box<invariant 'a, but b'>");
        expect($violations[2]->given)->toBe("Box<'c, d'>");

        expect($violations[3]->expected)->toBe('int');
        expect($violations[3]->given)->toBe('none');
    });
});
