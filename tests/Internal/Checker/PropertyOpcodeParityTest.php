<?php

declare(strict_types=1);

use TypePHP\Internal\Checker\MemberAssignChecker;
use TypePHP\Internal\RuntimeTypeChecker;

describe('MemberAssignChecker and RuntimeTypeChecker Opcode & Bitmask Parity', function () {
    test('all RuntimeTypeChecker PROP_OP_* constants match MemberAssignChecker OP_* constants bidirectionally', function () {
        $memberRef = new ReflectionClass(MemberAssignChecker::class);
        $runtimeRef = new ReflectionClass(RuntimeTypeChecker::class);

        $memberOps = [];
        foreach ($memberRef->getConstants() as $name => $value) {
            if (str_starts_with($name, 'OP_') && $name !== 'OP_FALLBACK') {
                $memberOps[$name] = $value;
            }
        }

        $runtimeOps = [];
        foreach ($runtimeRef->getConstants() as $name => $value) {
            if (str_starts_with($name, 'PROP_OP_')) {
                $runtimeOps[substr($name, 5)] = $value;
            }
        }

        expect($memberOps)->not->toBeEmpty();
        expect($runtimeOps)->toBe($memberOps);
    });

    test('all RuntimeTypeChecker PROP_BIT_* constants match MemberAssignChecker BIT_* constants and are distinct powers of two', function () {
        $memberRef = new ReflectionClass(MemberAssignChecker::class);
        $runtimeRef = new ReflectionClass(RuntimeTypeChecker::class);

        $memberBits = [];
        foreach ($memberRef->getConstants() as $name => $value) {
            if (str_starts_with($name, 'BIT_')) {
                $memberBits[$name] = $value;
            }
        }

        $runtimeBits = [];
        foreach ($runtimeRef->getConstants() as $name => $value) {
            if (str_starts_with($name, 'PROP_BIT_')) {
                $runtimeBits[substr($name, 5)] = $value;
            }
        }

        expect($memberBits)->not->toBeEmpty();
        expect($runtimeBits)->toBe($memberBits);

        $combinedMask = 0;
        foreach ($memberBits as $name => $bit) {
            expect($bit)->toBeInt()
                ->and($bit)->toBeGreaterThan(0)
                ->and(($bit & ($bit - 1)))->toBe(0, "{$name} must be a power of two")
                ->and(($combinedMask & $bit))->toBe(0, "{$name} collides with another bitmask")
            ;

            $combinedMask |= $bit;
        }
    });
});
