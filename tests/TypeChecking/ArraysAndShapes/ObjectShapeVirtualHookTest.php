<?php

declare(strict_types=1);

namespace TypePHP\Tests\TypeChecking\ArraysAndShapes;

use TypePHP\Exception\TypeError;
use TypePHP\Tests\Fixtures\Properties\VirtualHookArrayHolderFixture;
use TypePHP\Tests\Fixtures\Properties\VirtualHookGenericCollectionFixture;
use TypePHP\Tests\Fixtures\Properties\VirtualHookNullDiscriminatorFixture;
use TypePHP\Tests\Fixtures\Properties\VirtualHookPrivateDiscriminatorFixture;
use TypePHP\Tests\Fixtures\Properties\VirtualHookUserFixture;

if (\PHP_VERSION_ID >= 80400) {
    require_once __DIR__ . '/../../Fixtures/Properties/VirtualHookShapeFixture.php';
} else {
    return;
}

/**
 * @param object{fullName: non-empty-string} $user
 */
function virtualHookAcceptFullName(object $user): string
{
    /** @var string */
    return $user->fullName;
}

/**
 * @param object{computedSecret: positive-int} $user
 */
function virtualHookAcceptComputedSecret(object $user): void
{
}

/**
 * @param object{writeOnly?: string} $user
 */
function virtualHookAcceptOptionalWriteOnly(object $user): void
{
}

/**
 * @param object{writeOnly: string} $user
 */
function virtualHookAcceptRequiredWriteOnly(object $user): void
{
}

/**
 * @param object{backedHooked?: positive-int} $user
 */
function virtualHookAcceptOptionalBacked(object $user): void
{
}

/**
 * @param object{backedHooked: positive-int} $user
 */
function virtualHookAcceptRequiredBacked(object $user): void
{
}

/**
 * @param object{kind: null, val: positive-int}|object{kind: 'b', text: non-empty-string} $event
 */
function virtualHookAcceptNullDiscriminatedUnion(object $event): void
{
}

/**
 * @param object{kind: 'a', val: positive-int}|object{kind: 'b', text: non-empty-string} $event
 */
function virtualHookAcceptPrivateDiscriminatedUnion(object $event): void
{
}

/**
 * @param VirtualHookGenericCollectionFixture<list<int>> $box
 */
function virtualHookAcceptGenericListBox(VirtualHookGenericCollectionFixture $box): void
{
}

describe('PHP 8.4 Virtual Property Hooks in Validators', function () {
    beforeEach(function () {
        if (\PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('Property hooks require PHP 8.4+');
        }
    });

    describe('ObjectShapeValidator with Virtual & Backed Property Hooks', function () {
        test('reads and validates public virtual get-hook property without crashing on isInitialized()', function () {
            $validUser = new VirtualHookUserFixture('Ada', 'Lovelace');
            expect(virtualHookAcceptFullName($validUser))->toBe('Ada Lovelace');

            $emptyUser = new VirtualHookUserFixture('', '');
            expect(fn () => virtualHookAcceptFullName($emptyUser))
                ->toThrow(TypeError::class, 'non-empty-string')
            ;
        });

        test('reads and validates non-public virtual get-hook property without crashing on isInitialized()', function () {
            $user = new VirtualHookUserFixture();

            expect(fn () => virtualHookAcceptComputedSecret($user))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('handles virtual write-only (set-only) properties cleanly for optional and required shape items', function () {
            $user = new VirtualHookUserFixture();

            virtualHookAcceptOptionalWriteOnly($user);

            expect(fn () => virtualHookAcceptRequiredWriteOnly($user))
                ->toThrow(TypeError::class, 'write-only')
            ;
        });

        test('still validates uninitialized and initialized backed hooked properties', function () {
            $user = new VirtualHookUserFixture();

            virtualHookAcceptOptionalBacked($user);

            expect(fn () => virtualHookAcceptRequiredBacked($user))
                ->toThrow(TypeError::class, 'uninitialized')
            ;

            $user->initBackedHooked(-10);

            expect(fn () => virtualHookAcceptRequiredBacked($user))
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });
    });

    describe('UnionValidator Discriminator Detection on Virtual Hooked Properties', function () {
        test('detects virtual get-hook property returning null as discriminator match and reports deep branch error', function () {
            $event = new VirtualHookNullDiscriminatorFixture();

            expect(fn () => virtualHookAcceptNullDiscriminatedUnion($event))
                ->toThrow(TypeError::class, '->val must be of type positive-int')
            ;
        });

        test('detects non-public virtual get-hook property as discriminator match and reports deep branch error', function () {
            $event = new VirtualHookPrivateDiscriminatorFixture();

            expect(fn () => virtualHookAcceptPrivateDiscriminatedUnion($event))
                ->toThrow(TypeError::class, '->val must be of type positive-int')
            ;
        });
    });

    describe('MemberAssignChecker & TemplateManager on Virtual Hooked Properties', function () {
        test('handles unset and dimension mutations on virtual array property without crashing on isInitialized()', function () {
            $holder = new VirtualHookArrayHolderFixture();

            expect(fn () => $holder->tags[0] = '')
                ->toThrow(TypeError::class, 'non-empty-string')
            ;

            unset($holder->tags[0]);
            expect($holder->tags)->toBe([]);

            $holder->meta['count'] = 2;
            expect($holder->meta)->toBe(['name' => 'Ada', 'count' => 2]);

            expect(fn () => $holder->meta['count'] = -1)
                ->toThrow(TypeError::class, 'positive-int')
            ;
        });

        test('skips virtual hooked properties during shallow collection refinement check', function () {
            $box = new VirtualHookGenericCollectionFixture([1, 2, 3]);

            expect(fn () => virtualHookAcceptGenericListBox($box))
                ->toThrow(TypeError::class)
            ;
        });
    });
});
