<?php

declare(strict_types=1);

namespace TypePHP\Tests\Fixtures\Types;

class WidenedSetHooks
{
    /**
     * @var positive-int
     */
    public int $age = 1 {
        set(int|string $v) {
            $parsed = (int) $v;
            $this->age = $parsed > 0 ? $parsed : 1;
        }
    }

    /**
     * @var positive-int
     */
    public int $score = 1 {
        /** @param int|numeric-string $v */
        set(int|string $v) {
            $parsed = (int) $v;
            $this->score = $parsed > 0 ? $parsed : 1;
        }
    }

    /**
     * @var non-empty-string
     */
    public string $tag = 'default' {
        /** @param string $v */
        set(string $v) {
            $trimmed = trim($v);
            $this->tag = $trimmed !== '' ? $trimmed : 'default';
        }
    }

    /**
     * @var positive-int
     */
    public int $clamped = 1 {
        set(int|string $v) => max(1, (int) $v);
    }

    /**
     * @var positive-int
     */
    public int $brokenExpr = 1 {
        set(int|string $v) => (int) $v - 100;
    }

    /**
     * @var positive-int
     */
    public int $brokenBlock = 1 {
        set(int|string $v) {
            $this->brokenBlock = (int) $v - 100;
        }
    }

    /**
     * @var positive-int
     */
    public int $_virtualBacking = 1;

    /**
     * @var positive-int
     */
    public int $virtualClamped {
        get => $this->_virtualBacking;
        set(int|string $v) => $this->_virtualBacking = max(1, (int) $v);
    }
}
