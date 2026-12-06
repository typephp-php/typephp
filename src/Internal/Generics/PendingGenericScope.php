<?php

declare(strict_types=1);

namespace TypePHP\Internal\Generics;

/**
 * RAII guard ensuring pending constructor generic instantiations are popped on scope exit,
 * including when constructor argument evaluation or the constructor body throws an exception.
 *
 * @internal
 */
final class PendingGenericScope
{
    private bool $released = false;

    public function release(): void
    {
        if (! $this->released) {
            $this->released = true;
            TemplateManager::popPendingInstantiation();
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
