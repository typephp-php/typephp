<?php

declare(strict_types=1);

namespace TypePHP;

use TypePHP\Internal\Ast\ContractVisitor;
use TypePHP\Internal\Generics\TemplateManager;
use TypePHP\Internal\Io\StreamWrapper;
use TypePHP\Internal\Reporting\ViolationCollector;
use TypePHP\Internal\Reporting\ViolationRecord;
use TypePHP\Internal\Util\Config;
use TypePHP\Internal\Util\PathMatcher;

final class TypePHP
{
    /**
     * Boots TypePHP and registers the custom StreamWrapper protocol.
     */
    public static function boot(): void
    {
        StreamWrapper::register(Config::get());

        if (Config::isEnabled() && Config::getOnViolation() === 'report') {
            ViolationCollector::registerShutdownHandler();
        }
    }

    /**
     * Returns all type contract violations recorded during execution in report mode.
     *
     * @return list<ViolationRecord>
     */
    public static function getViolations(): array
    {
        return ViolationCollector::getViolations();
    }

    /**
     * Clears all recorded type contract violations.
     */
    public static function clearViolations(): void
    {
        ViolationCollector::clear();
    }

    /**
     * Consolidates worker shards and exports the master JSON report file.
     */
    public static function exportReport(?string $filePath = null): ?string
    {
        return ViolationCollector::exportReport($filePath);
    }

    /**
     * Returns the bound generic type for a template parameter on an object instance (Reified Generics).
     * If no template name is specified on a single-template class, returns the bound type automatically.
     */
    public static function getGenericType(object $instance, ?string $templateName = null): ?string
    {
        $types = self::getGenericTypes($instance);
        if (\count($types) === 0) {
            return null;
        }

        if ($templateName !== null && isset($types[$templateName])) {
            return $types[$templateName];
        }

        if ($templateName === null && \count($types) === 1) {
            return reset($types);
        }

        return $types['T'] ?? $types['TValue'] ?? $types['TElement'] ?? $types['V'] ?? null;
    }

    /**
     * Returns all bound generic template parameters for an object instance as a key-value array.
     *
     * @return array<string, string>
     */
    public static function getGenericTypes(object $instance): array
    {
        $boundNodes = TemplateManager::getBoundTemplatesForInstance($instance);
        $types = [];

        foreach ($boundNodes as $name => $node) {
            $types[$name] = (string) $node;
        }

        return $types;
    }

    /**
     * Returns the declared variance ('covariant', 'contravariant', or 'invariant') for a template parameter on an object instance.
     */
    public static function getGenericVariance(object $instance, ?string $templateName = null): string
    {
        $variances = self::getGenericVariances($instance);
        if (\count($variances) === 0) {
            return 'invariant';
        }

        if ($templateName !== null && isset($variances[$templateName])) {
            return $variances[$templateName];
        }

        if (\count($variances) === 1) {
            return reset($variances);
        }

        return $variances['T'] ?? $variances['TValue'] ?? $variances['TElement'] ?? $variances['V'] ?? 'invariant';
    }

    /**
     * Returns all declared template variances ('covariant', 'contravariant', or 'invariant') for an object instance.
     *
     * @return array<string, string>
     */
    public static function getGenericVariances(object $instance): array
    {
        return TemplateManager::getTemplateVariances($instance);
    }

    /**
     * Returns the current resolved global configuration settings.
     *
     * @return array<string, mixed>
     */
    public static function getConfig(): array
    {
        return Config::get();
    }

    /**
     * Dynamically overrides configuration settings at runtime.
     * Useful for test environments and custom setup scripts.
     *
     * @param array<string, mixed> $config
     */
    public static function setConfig(array $config): void
    {
        Config::set($config);
    }

    /**
     * Resets the configuration cache back to typephp.php defaults.
     * Useful for test isolation between test runs.
     */
    public static function resetConfig(): void
    {
        Config::reset();
    }

    /**
     * Registers a Phase 1 source preprocessor for a custom file extension (e.g. 'tphp').
     *
     * @param callable(string $source, string $filePath): string $preprocessor
     */
    public static function registerPreprocessor(string $extension, callable $preprocessor, string $version = ''): void
    {
        StreamWrapper::registerPreprocessor($extension, $preprocessor, $version);
    }

    /**
     * Unregisters a previously registered source preprocessor for a file extension.
     */
    public static function unregisterPreprocessor(string $extension): void
    {
        StreamWrapper::unregisterPreprocessor($extension);
    }

    /**
     * Registers a custom class file locator used for cross-file metadata resolution without autoloading.
     *
     * @param callable(string $fqcn): ?string $locator
     */
    public static function registerClassLocator(callable $locator): void
    {
        ContractVisitor::registerClassLocator($locator);
    }

    /**
     * Clears all registered custom class file locators.
     */
    public static function clearClassLocators(): void
    {
        ContractVisitor::clearClassLocators();
    }

    /**
     * Registers a directory or file path as library-internal so its frames are omitted from
     * TypeError traces and excluded from instrumentation.
     */
    public static function registerInternalPath(string $path): void
    {
        PathMatcher::registerInternalPath($path);
    }

    /**
     * Clears all externally registered internal library paths.
     */
    public static function clearInternalPaths(): void
    {
        PathMatcher::clearInternalPaths();
    }
}
