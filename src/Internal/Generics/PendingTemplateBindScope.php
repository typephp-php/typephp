<?php

declare(strict_types=1);

namespace TypePHP\Internal\Generics;

/**
 * RAII guard ensuring pending call-site @template-bind entries are popped on scope exit,
 * including when the callee throws an exception.
 *
 * @internal
 */
final class PendingTemplateBindScope
{
    private bool $released = false;

    public function release(): void
    {
        if (! $this->released) {
            $this->released = true;
            TemplateManager::popPendingTemplateBind();
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
