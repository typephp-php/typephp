<?php

declare(strict_types=1);

namespace TypePHP\Internal\Diagnostic;

use TypePHP\Internal\Util\Config;

/**
 * @internal Writes the exceptions TypePHP swallows to stay fail-open to the PHP error log when TYPEPHP_DEBUG is set.
 */
final class DebugLog
{
    public static function swallowed(\Throwable $e): void
    {
        if (! Config::isDebugEnabled()) {
            return;
        }

        $catchSite = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0];

        error_log(\sprintf(
            '[TypePHP Debug] Swallowed %s: %s (thrown at %s:%d, swallowed at %s:%d)',
            $e::class,
            $e->getMessage(),
            $e->getFile(),
            $e->getLine(),
            $catchSite['file'] ?? 'unknown',
            $catchSite['line'] ?? 0
        ));
    }
}
