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

    /**
     * Releases the pending entry and returns it if the callee never consumed it
     * (e.g. a function preloaded before TypePHP booted or excluded from instrumentation).
     *
     * @return array{typeArgsString: string, file: string, namespace: string, caller: ?string, callerThis: ?object, target: ?string}|null
     */
    public function releaseAndTakeUnconsumed(): ?array
    {
        if (! $this->released) {
            $this->released = true;

            return TemplateManager::popPendingTemplateBindAndReturnIfUnconsumed();
        }

        return null;
    }

    public function __destruct()
    {
        $this->release();
    }
}
