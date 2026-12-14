<?php

declare(strict_types=1);

namespace TypePHP\Internal\Cli;

use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Util\Config;
use TypePHP\TypePHP;

/**
 * @internal Executes TypePHP CLI commands.
 */
final class RunCommand implements CommandInterface
{
    private const VALID_PHP_EXTENSIONS = ['php', 'phtml', 'php5', 'php7', 'php8', 'phps'];

    public function execute(array $args, $outputStream = STDOUT, $errorStream = STDERR): int
    {
        $c = [CliFormatter::class, 'color'];

        $target = null;
        $givenTargetCandidate = null;

        foreach ($args as $arg) {
            if (! str_starts_with($arg, '--') && ! str_starts_with($arg, '-')) {
                $givenTargetCandidate = $arg;
                $ext = strtolower(pathinfo($arg, PATHINFO_EXTENSION));

                if (
                    $ext !== ''
                    && ! \in_array($ext, self::VALID_PHP_EXTENSIONS, strict: true)
                    && ! StreamWrapper::hasPreprocessorExtension($arg)
                ) {
                    fwrite($errorStream, "\n  " . $c(' TYPEPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
                    fwrite($errorStream, '  ' . $c('✗', 'red') . ' Target file ' . $c('"' . $arg . '"', 'bold') . " is not a PHP script file. TypePHP can only execute PHP files.\n\n");

                    return 1;
                }

                if (file_exists($arg)) {
                    $target = $arg;
                }

                break;
            }
        }

        if ($givenTargetCandidate !== null && $target === null) {
            fwrite($errorStream, "\n  " . $c(' TYPEPHP ', 'badge_red') . ' ' . $c('Error', 'bold') . "\n\n");
            fwrite($errorStream, '  ' . $c('✗', 'red') . ' Target script file ' . $c('"' . $givenTargetCandidate . '"', 'bold') . " does not exist or is not readable.\n\n");

            return 1;
        }

        if ($target === null) {
            (new HelpCommand())->execute($args, $outputStream, $errorStream);

            return 1;
        }

        try {
            $realTarget = realpath($target);
            if ($realTarget !== false) {
                $normalizedTarget = str_replace('\\', '/', $realTarget);
                $currentConfig = Config::get();
                $includes = [];

                if (\is_array($currentConfig['include'] ?? null)) {
                    foreach ($currentConfig['include'] as $inc) {
                        if (\is_string($inc)) {
                            $includes[] = $inc;
                        }
                    }
                }

                $includes[] = $normalizedTarget;

                Config::set([
                    'include' => array_values(array_unique($includes)),
                ]);
            }

            set_error_handler(static function (int $errno, string $errstr) use ($errorStream): bool {
                if ($errno === E_USER_WARNING && str_starts_with($errstr, '[TypePHP Violation]')) {
                    $cleaned = preg_replace('/, (?:called in|in) (.*?) on line (\d+)$/', ' in $1 on line $2', $errstr) ?? $errstr;
                    fwrite($errorStream, "PHP Warning:  {$cleaned}\n");

                    return true;
                }

                return false;
            }, E_USER_WARNING);

            TypePHP::boot();

            if ($realTarget !== false) {
                require $realTarget;
            }
        } catch (\Throwable $e) {
            $class = \get_class($e);
            $file = $e->getFile();
            $line = $e->getLine();
            $msg = $e->getMessage();

            fwrite($errorStream, "PHP Fatal error:  Uncaught {$class}: {$msg} in {$file} on line {$line}\n");
            fwrite($errorStream, "Stack trace:\n");
            fwrite($errorStream, "#0 {main}\n");
            fwrite($errorStream, "  thrown in {$file} on line {$line}\n");

            return 255;
        } finally {
            restore_error_handler();
        }

        return 0;
    }
}
