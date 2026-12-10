<?php

declare(strict_types=1);

use TypePHP\Internal\Checker\GeneratorChecker;
use TypePHP\Internal\Checker\MemberAssignChecker;
use TypePHP\Internal\RuntimeTypeChecker;
use TypePHP\Internal\Wrapper\IterableWrapper;
use TypePHP\Internal\Wrapper\IteratorProxy;

/**
 * @param class-string $class
 *
 * @return array<string, mixed>
 */
function extractPrefixedConstants(string $class, string $prefix, ?string $stripPrefix = null, array $exclude = []): array
{
    $ref = new ReflectionClass($class);
    $result = [];

    foreach ($ref->getConstants() as $name => $value) {
        if (! str_starts_with($name, $prefix) || \in_array($name, $exclude, true)) {
            continue;
        }

        $key = $stripPrefix !== null && str_starts_with($name, $stripPrefix)
            ? substr($name, \strlen($stripPrefix))
            : $name;
        $result[$key] = $value;
    }

    return $result;
}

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

describe('Cross-Class Opcode & Bitmask Parity', function () {
    test('MemberAssignChecker OP_* / BIT_* match RuntimeTypeChecker PROP_OP_* / PROP_BIT_*', function () {
        $allMemberOps = extractPrefixedConstants(MemberAssignChecker::class, 'OP_');
        expect(array_values($allMemberOps))->toHaveCount(\count(array_unique($allMemberOps)));

        $memberOps = extractPrefixedConstants(MemberAssignChecker::class, 'OP_', exclude: ['OP_FALLBACK']);
        $runtimeOps = extractPrefixedConstants(RuntimeTypeChecker::class, 'PROP_OP_', stripPrefix: 'PROP_');

        expect($memberOps)->not->toBeEmpty()->and($runtimeOps)->toBe($memberOps);

        $memberBits = extractPrefixedConstants(MemberAssignChecker::class, 'BIT_');
        $runtimeBits = extractPrefixedConstants(RuntimeTypeChecker::class, 'PROP_BIT_', stripPrefix: 'PROP_');

        expect($memberBits)->not->toBeEmpty()->and($runtimeBits)->toBe($memberBits);

        $combinedMask = 0;
        foreach ($memberBits as $name => $bit) {
            expect($bit)->toBeInt()
                ->and($bit)->toBeGreaterThan(0)
                ->and($bit & ($bit - 1))->toBe(0, "{$name} must be a power of two")
                ->and($combinedMask & $bit)->toBe(0, "{$name} collides with another bitmask")
            ;
            $combinedMask |= $bit;
        }
    });

    test('GeneratorChecker OP_* / BIT_* match RuntimeTypeChecker YIELD_OP_* / PROP_BIT_*', function () {
        $allGenOps = extractPrefixedConstants(GeneratorChecker::class, 'OP_');
        expect(array_values($allGenOps))->toHaveCount(\count(array_unique($allGenOps)));

        $genOps = extractPrefixedConstants(GeneratorChecker::class, 'OP_', exclude: ['OP_FALLBACK']);
        $runtimeYieldOps = extractPrefixedConstants(RuntimeTypeChecker::class, 'YIELD_OP_', stripPrefix: 'YIELD_');

        expect($genOps)->not->toBeEmpty()->and($runtimeYieldOps)->toBe($genOps);

        $genBits = extractPrefixedConstants(GeneratorChecker::class, 'BIT_');
        $runtimeBits = extractPrefixedConstants(RuntimeTypeChecker::class, 'PROP_BIT_', stripPrefix: 'PROP_');

        expect($genBits)->not->toBeEmpty()->and($runtimeBits)->toBe($genBits);
    });

    test('IterableWrapper OP_* / BIT_* match IteratorProxy OP_* / BIT_*', function () {
        $wrapperOps = extractPrefixedConstants(IterableWrapper::class, 'OP_');
        $proxyOps = extractPrefixedConstants(IteratorProxy::class, 'OP_');

        expect($wrapperOps)->not->toBeEmpty()
            ->and(array_values($wrapperOps))->toHaveCount(\count(array_unique($wrapperOps)))
            ->and($proxyOps)->toBe($wrapperOps)
        ;

        $wrapperBits = extractPrefixedConstants(IterableWrapper::class, 'BIT_');
        $proxyBits = extractPrefixedConstants(IteratorProxy::class, 'BIT_');

        expect($wrapperBits)->not->toBeEmpty()->and($proxyBits)->toBe($wrapperBits);

        $combinedMask = 0;
        foreach ($wrapperBits as $name => $bit) {
            expect($bit)->toBeInt()
                ->and($bit)->toBeGreaterThan(0)
                ->and($bit & ($bit - 1))->toBe(0, "{$name} must be a power of two")
                ->and($combinedMask & $bit)->toBe(0, "{$name} collides with another bitmask")
            ;
            $combinedMask |= $bit;
        }
    });
});
