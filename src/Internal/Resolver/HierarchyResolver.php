<?php

declare(strict_types=1);

namespace TypePHP\Internal\Resolver;

use ReflectionClass;
use ReflectionMethod;
use TypePHP\Internal\Diagnostic\DebugLog;

/**
 * @internal Resolves class, interface, trait, and method inheritance hierarchies from child to root.
 */
final class HierarchyResolver
{
    /**
     * In-memory 2D cache for resolved ReflectionMethod hierarchy arrays:
     * [$className][$methodName] => list<ReflectionMethod>.
     *
     * @var array<string, array<string, list<ReflectionMethod>>>
     */
    private static array $methodHierarchyCache = [];

    /**
     * In-memory cache for resolved ReflectionClass hierarchy arrays.
     *
     * @var array<string, array<int, ReflectionClass<object>>>
     */
    private static array $classHierarchyCache = [];

    /**
     * In-memory cache for class trait aliases.
     *
     * @var array<string, array<string, string>>
     */
    private static array $traitAliasCache = [];

    /**
     * Boolean fast-path cache: true if class (or any ancestor) has trait aliases, false if not.
     * Avoids array allocation and comparison for the common "no traits" case.
     *
     * @var array<string, bool>
     */
    public static array $hasTraitAliasesCache = [];

    /**
     * O(1) lookup set of "ClassName::originMethodName" keys for trait methods targeted
     * by a trait alias on ClassName (or any parent class).
     *
     * @var array<string, true>
     */
    public static array $aliasedOriginKeyCache = [];

    /**
     * Cache for 4-way class/interface/trait/enum existence checks.
     * Avoids repeated existence checks for the same class name.
     *
     * @var array<string, bool>
     */
    private static array $classExistsCache = [];

    /**
     * Resets the hierarchy cache. Useful for test isolation.
     */
    public static function reset(): void
    {
        self::$methodHierarchyCache = [];
        self::$classHierarchyCache = [];
        self::$traitAliasCache = [];
        self::$hasTraitAliasesCache = [];
        self::$aliasedOriginKeyCache = [];
        self::$classExistsCache = [];
    }

    /**
     * Checks whether a class, interface, trait, or enum exists.
     * Caches the result to avoid repeated 4-way existence checks.
     */
    private static function typeExists(string $className): bool
    {
        if (isset(self::$classExistsCache[$className])) {
            return self::$classExistsCache[$className];
        }

        $exists = class_exists($className, false)
            || class_exists($className)
            || interface_exists($className)
            || trait_exists($className)
            || enum_exists($className);

        return self::$classExistsCache[$className] = $exists;
    }

    /**
     * Returns cached trait aliases for a given class.
     *
     * Optimized with boolean fast-path cache to avoid reflection
     * for classes known to not use traits.
     *
     * @return array<string, string>
     */
    public static function getTraitAliases(string $className): array
    {
        if (isset(self::$hasTraitAliasesCache[$className])) {
            if (! self::$hasTraitAliasesCache[$className]) {
                return [];
            }

            return self::$traitAliasCache[$className];
        }

        if (isset(self::$traitAliasCache[$className])) {
            return self::$traitAliasCache[$className];
        }

        if (! self::typeExists($className)) {
            self::$hasTraitAliasesCache[$className] = false;

            return self::$traitAliasCache[$className] = [];
        }

        try {
            /** @var class-string<object> $className */
            $ref = new ReflectionClass($className);
            $aliases = [];
            $current = $ref;
            while ($current !== false) {
                foreach ($current->getTraitAliases() as $aliasName => $target) {
                    if (! isset($aliases[$aliasName])) {
                        $aliases[$aliasName] = $target;
                    }
                }
                $current = $current->getParentClass();
            }

            self::$hasTraitAliasesCache[$className] = ($aliases !== []);
            foreach ($aliases as $target) {
                if (str_contains($target, '::')) {
                    $origMethod = explode('::', $target, 2)[1];
                    self::$aliasedOriginKeyCache[$className . '::' . $origMethod] = true;
                }
            }

            return self::$traitAliasCache[$className] = $aliases;
        } catch (\Throwable $e) {
            DebugLog::swallowed($e); // @codeCoverageIgnore
            self::$hasTraitAliasesCache[$className] = false;

            return self::$traitAliasCache[$className] = [];
        }
    }

    /**
     * Builds an array of ReflectionMethods representing the inheritance hierarchy from child to root.
     *
     * @return list<ReflectionMethod>
     */
    public static function getMethodHierarchy(ReflectionMethod $ref, ?string $targetClassName = null): array
    {
        $declaringClassName = $ref->class;
        $targetClassName ??= $declaringClassName;
        $methodName = $ref->getName();

        if (isset(self::$methodHierarchyCache[$targetClassName][$methodName])) {
            return self::$methodHierarchyCache[$targetClassName][$methodName];
        }

        $hierarchy = [$ref];
        $seen = [$declaringClassName . '::' . $methodName => true];

        /** @var class-string<object> $targetClassName */
        $targetClass = self::typeExists($targetClassName)
            ? new ReflectionClass($targetClassName)
            : new ReflectionClass($declaringClassName);

        $traitAliases = self::getTraitAliases($targetClass->getName());
        if (isset($traitAliases[$methodName])) {
            [$traitName, $originalMethodName] = explode('::', $traitAliases[$methodName], 2);
            if (trait_exists($traitName)) {
                $traitRef = new ReflectionClass($traitName);
                if ($traitRef->hasMethod($originalMethodName)) {
                    $m = $traitRef->getMethod($originalMethodName);
                    $key = $m->class . '::' . $m->getName();
                    if (! isset($seen[$key])) {
                        $seen[$key] = true;
                        $hierarchy[] = $m;
                    }
                }
            }
        }

        $parent = $targetClass->getParentClass();
        while ($parent !== false) {
            if ($parent->hasMethod($methodName)) {
                $m = $parent->getMethod($methodName);
                $key = $m->class . '::' . $m->getName();
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $hierarchy[] = $m;
                }
            }
            $parent = $parent->getParentClass();
        }

        foreach ($targetClass->getInterfaces() as $interface) {
            if ($interface->hasMethod($methodName)) {
                $m = $interface->getMethod($methodName);
                $key = $m->class . '::' . $m->getName();
                if (! isset($seen[$key])) {
                    $seen[$key] = true;
                    $hierarchy[] = $m;
                }
            }
        }

        /** @var array<string, true> $aliasedTargets */
        $aliasedTargets = [];
        foreach ($traitAliases as $target) {
            $aliasedTargets[strtolower(ltrim($target, '\\'))] = true;
        }

        $refFile = $ref->getFileName();
        $refStartLine = $ref->getStartLine();
        $traits = $targetClass->getTraits();
        $originTraitName = null;

        if ($refFile !== false && $refStartLine !== false) {
            foreach ($traits as $trait) {
                if ($trait->hasMethod($methodName)) {
                    $tm = $trait->getMethod($methodName);
                    if ($tm->getFileName() === $refFile && $tm->getStartLine() === $refStartLine) {
                        $originTraitName = $trait->getName();

                        break;
                    }
                }
            }
        }

        foreach ($traits as $trait) {
            if (! $trait->hasMethod($methodName)) {
                continue;
            }

            $traitName = $trait->getName();
            if ($originTraitName !== null && $traitName !== $originTraitName) {
                continue;
            }

            if ($originTraitName === null && isset($aliasedTargets[strtolower($traitName . '::' . $methodName)])) {
                continue;
            }

            $m = $trait->getMethod($methodName);
            $key = $m->class . '::' . $m->getName();
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $hierarchy[] = $m;
            }
        }

        return self::$methodHierarchyCache[$targetClassName][$methodName] = $hierarchy;
    }

    /**
     * Builds an array of ReflectionClasses representing the complete inheritance hierarchy from child to root.
     * Traverses parent classes, implemented interfaces, and used traits across all levels iteratively.
     *
     * @param ReflectionClass<object> $ref
     *
     * @return array<int, ReflectionClass<object>>
     */
    public static function getClassHierarchy(ReflectionClass $ref): array
    {
        $cacheKey = $ref->getName();
        if (isset(self::$classHierarchyCache[$cacheKey])) {
            return self::$classHierarchyCache[$cacheKey];
        }

        /** @var list<ReflectionClass<object>> $hierarchy */
        $hierarchy = [$ref];
        $visited = [$ref->getName() => true];
        $i = 0;

        while (isset($hierarchy[$i])) {
            $current = $hierarchy[$i];
            $i++;

            $parent = $current->getParentClass();
            if ($parent !== false) {
                $pName = $parent->getName();
                if (! isset($visited[$pName])) {
                    $visited[$pName] = true;
                    $hierarchy[] = $parent;
                }
            }

            foreach ($current->getInterfaces() as $interface) {
                $ifName = $interface->getName();
                if (! isset($visited[$ifName])) {
                    $visited[$ifName] = true;
                    $hierarchy[] = $interface;
                }
            }

            foreach ($current->getTraits() as $trait) {
                $trName = $trait->getName();
                if (! isset($visited[$trName])) {
                    $visited[$trName] = true;
                    $hierarchy[] = $trait;
                }
            }
        }

        return self::$classHierarchyCache[$cacheKey] = $hierarchy;
    }
}
