<?php

declare(strict_types=1);

use TypePHP\Exception\TypeError;

abstract class TddInheritedPrivateBase
{
    /**
     * @var array<string, array{label: string, note?: string}>
     */
    private array $items = [
        'a' => ['label' => 'A'],
    ];

    /**
     * @return array<string, array{label: string, note?: string}>
     */
    public function setNote(string $key, mixed $note): array
    {
        $this->items[$key]['note'] = $note;

        return $this->items;
    }

    /**
     * @return array<string, array{label: string, note?: string}>
     */
    public function unsetNote(string $key): array
    {
        $this->items[$key]['note'] = 'temp';
        unset($this->items[$key]['note']);

        return $this->items;
    }

    /**
     * @return array<string, array{label: string, note?: string}>
     */
    public function unsetLabel(string $key): array
    {
        unset($this->items[$key]['label']);

        return $this->items;
    }
}

final class TddInheritedPrivateChild extends TddInheritedPrivateBase
{
}

abstract class TddInheritedPrivateMid extends TddInheritedPrivateBase
{
}

final class TddInheritedPrivateGrandChild extends TddInheritedPrivateMid
{
}

abstract class TddInheritedProtectedBase
{
    /**
     * @var array<string, array{label: string, note?: string}>
     */
    protected array $items = [
        'a' => ['label' => 'A'],
    ];

    /**
     * @return array<string, array{label: string, note?: string}>
     */
    public function setNoteFromBase(string $key, mixed $note): array
    {
        $this->items[$key]['note'] = $note;

        return $this->items;
    }
}

final class TddInheritedProtectedChild extends TddInheritedProtectedBase
{
    /**
     * @return array<string, array{label: string, note?: string}>
     */
    public function setNoteFromChild(string $key, mixed $note): array
    {
        $this->items[$key]['note'] = $note;

        return $this->items;
    }
}

abstract class TddShadowedPrivateBase
{
    /**
     * @var array<string, array{label: string, note?: string}>
     */
    private array $items = [
        'a' => ['label' => 'BaseLabel'],
    ];

    /**
     * @return array<string, array{label: string, note?: string}>
     */
    public function updateBaseNote(mixed $note): array
    {
        $this->items['a']['note'] = $note;

        return $this->items;
    }
}

final class TddShadowedPrivateChild extends TddShadowedPrivateBase
{
    /**
     * @var array<string, array{count: int, tag?: string}>
     */
    private array $items = [
        'a' => ['count' => 1],
    ];

    /**
     * @return array<string, array{count: int, tag?: string}>
     */
    public function updateChildTag(mixed $tag): array
    {
        $this->items['a']['tag'] = $tag;

        return $this->items;
    }
}

describe('Inherited Property Member Mutations (TDD Baseline)', function () {
    describe('Private Property Declared on Parent, Mutated on Subclass', function () {
        test('allows valid nested array-shape write on direct subclass instance', function () {
            $child = new TddInheritedPrivateChild();

            expect($child->setNote('a', 'x'))->toBe([
                'a' => ['label' => 'A', 'note' => 'x'],
            ]);
        });

        test('allows valid nested array-shape write on multi-level subclass instance', function () {
            $grandChild = new TddInheritedPrivateGrandChild();

            expect($grandChild->setNote('a', 'deep'))->toBe([
                'a' => ['label' => 'A', 'note' => 'deep'],
            ]);
        });

        test('rejects invalid nested value type on parent private property', function () {
            $child = new TddInheritedPrivateChild();

            expect(fn () => $child->setNote('a', 123))
                ->toThrow(TypeError::class, "['a']['note'] must be of type string")
            ;
        });

        test('rejects nested write creating entry missing required shape key', function () {
            $child = new TddInheritedPrivateChild();

            expect(fn () => $child->setNote('missing', 'x'))
                ->toThrow(TypeError::class, "['missing'] is missing required key 'label'")
            ;
        });

        test('allows unsetting optional nested key on parent private property', function () {
            $child = new TddInheritedPrivateChild();

            expect($child->unsetNote('a'))->toBe([
                'a' => ['label' => 'A'],
            ]);
        });

        test('rejects unsetting required nested key on parent private property', function () {
            $child = new TddInheritedPrivateChild();

            expect(fn () => $child->unsetLabel('a'))
                ->toThrow(TypeError::class, "['a'] is missing required key 'label'")
            ;
        });
    });

    describe('Protected Property Declared on Parent, Mutated on Subclass', function () {
        test('allows valid nested array-shape write from base method on subclass instance', function () {
            $child = new TddInheritedProtectedChild();

            expect($child->setNoteFromBase('a', 'x'))->toBe([
                'a' => ['label' => 'A', 'note' => 'x'],
            ]);
        });

        test('allows valid nested array-shape write from child method on subclass instance', function () {
            $child = new TddInheritedProtectedChild();

            expect($child->setNoteFromChild('a', 'y'))->toBe([
                'a' => ['label' => 'A', 'note' => 'y'],
            ]);
        });

        test('rejects invalid nested value type on inherited protected property', function () {
            $child = new TddInheritedProtectedChild();

            expect(fn () => $child->setNoteFromBase('a', 123))
                ->toThrow(TypeError::class, "['a']['note'] must be of type string")
            ;
        });
    });

    describe('Shadowed Private Properties with Same Name in Parent and Child', function () {
        test('validates parent method write against parent private property contract', function () {
            $child = new TddShadowedPrivateChild();

            expect($child->updateBaseNote('hello'))->toBe([
                'a' => ['label' => 'BaseLabel', 'note' => 'hello'],
            ]);
        });

        test('validates child method write against child private property contract', function () {
            $child = new TddShadowedPrivateChild();

            expect($child->updateChildTag('v1'))->toBe([
                'a' => ['count' => 1, 'tag' => 'v1'],
            ]);
        });

        test('rejects invalid write to parent private property even when child shadows the same name', function () {
            $child = new TddShadowedPrivateChild();

            expect(fn () => $child->updateBaseNote(999))
                ->toThrow(TypeError::class, "['a']['note'] must be of type string")
            ;
        });
    });
});
