<?php

declare(strict_types=1);

namespace TypePHP\Tests\Fixtures\Domain;

/**
 * @template T
 */
final class EliminationBox
{
    /**
     * @var T|null
     */
    public mixed $item = null;

    /**
     * @param T $item
     */
    public function set(mixed $item): void
    {
        $this->item = $item;
    }
}
