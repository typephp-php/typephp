<?php

declare(strict_types=1);

namespace TypePHP\Internal\Util;

use stdClass;
use TypePHP\Internal\Diagnostic\DebugLog;

/**
 * @internal Navigates and mutates a data structure along an accessor chain on an isolated copy.
 */
final class StructureMutator
{
    /**
     * Applies a prospective mutation along an accessor chain on an isolated copy of root.
     *
     * @param list<array{0: 'dim'|'prop', 1: mixed}> $chain
     */
    public static function mutateCopy(mixed $root, array $chain, mixed $value): mixed
    {
        $copy = \is_object($root) ? clone $root : $root;

        $current = &$copy;
        $count = \count($chain);

        for ($i = 0; $i < $count; $i++) {
            [$kind, $key] = $chain[$i];
            $isLast = ($i === $count - 1);

            if ($kind === 'dim') {
                if ($key === null) {
                    if (! \is_array($current)) {
                        $current = [];
                    }
                    if ($isLast) {
                        $current[] = $value;
                    } else {
                        $current[] = [];
                        $keys = array_keys($current);
                        $lastKey = end($keys);
                        $current = &$current[$lastKey];
                    }
                } else {
                    $arrayKey = \is_int($key) ? $key : (\is_string($key) ? $key : '');
                    if (! \is_array($current)) {
                        $current = [];
                    }

                    if ($isLast) {
                        // Detach any shared PHP zend_reference at $arrayKey without altering key order
                        $isolated = $value;
                        $current[$arrayKey] = &$isolated;
                        unset($isolated);
                    } else {
                        if (! isset($current[$arrayKey]) || (! \is_array($current[$arrayKey]) && ! \is_object($current[$arrayKey]))) {
                            $isolated = [];
                        } elseif (\is_object($current[$arrayKey])) {
                            $isolated = clone $current[$arrayKey];
                        } else {
                            $isolated = $current[$arrayKey];
                        }
                        $current[$arrayKey] = &$isolated;
                        unset($isolated);
                        $current = &$current[$arrayKey];
                    }
                }
            } elseif ($kind === 'prop') {
                $propName = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
                if (! \is_object($current)) {
                    $current = new stdClass();
                }

                if ($isLast) {
                    if ($current instanceof stdClass) {
                        $isolated = $value;
                        $current->$propName = &$isolated;
                        unset($isolated);
                    } else {
                        // @phpstan-ignore property.dynamicName
                        $current->$propName = $value;
                    }
                } else {
                    // @phpstan-ignore property.dynamicName
                    $propVal = $current->$propName ?? null;
                    if (! \is_object($propVal) && ! \is_array($propVal)) {
                        $isolated = new stdClass();
                    } elseif (\is_object($propVal)) {
                        $isolated = clone $propVal;
                    } else {
                        $isolated = $propVal;
                    }

                    if ($current instanceof stdClass) {
                        $current->$propName = &$isolated;
                        unset($isolated);
                    } else {
                        // @phpstan-ignore property.dynamicName
                        $current->$propName = $isolated;
                    }
                    // @phpstan-ignore property.dynamicName
                    $current = &$current->$propName;
                }
            }
        }
        unset($current);

        return $copy;
    }

    /**
     * Applies one or more unset operations along accessor chains on an isolated copy of root.
     *
     * @param list<list<array{0: 'dim'|'prop', 1: mixed}>> $chains
     */
    public static function unsetCopy(mixed $root, array $chains): mixed
    {
        $copy = \is_object($root) ? clone $root : $root;

        foreach ($chains as $chain) {
            if ($chain === []) {
                continue;
            }

            $current = &$copy;
            $count = \count($chain);

            for ($i = 0; $i < $count; $i++) {
                [$kind, $key] = $chain[$i];
                $isLast = ($i === $count - 1);

                if ($kind === 'dim') {
                    if (! \is_array($current) || $key === null) {
                        break;
                    }

                    if (\is_int($key) || \is_string($key)) {
                        $arrayKey = $key;
                    } elseif (\is_bool($key) || \is_float($key)) {
                        $arrayKey = (int) $key;
                    } else {
                        break;
                    }

                    if ($isLast) {
                        unset($current[$arrayKey]);
                    } else {
                        if (! \array_key_exists($arrayKey, $current)) {
                            break;
                        }

                        $next = $current[$arrayKey];
                        if (! \is_array($next) && ! \is_object($next)) {
                            break;
                        }

                        $isolated = \is_object($next) ? clone $next : $next;
                        $current[$arrayKey] = &$isolated;
                        unset($isolated);

                        $current = &$current[$arrayKey];
                    }
                } elseif ($kind === 'prop') {
                    $propName = \is_string($key) ? $key : (\is_int($key) ? (string) $key : '');
                    if (! \is_object($current) || $propName === '') {
                        break;
                    }

                    if ($isLast) {
                        // @phpstan-ignore property.dynamicName
                        unset($current->$propName);
                    } else {
                        try {
                            // @phpstan-ignore property.dynamicName
                            $propVal = $current->$propName ?? null;
                            if (! \is_array($propVal) && ! \is_object($propVal)) {
                                break;
                            }

                            $isolated = \is_object($propVal) ? clone $propVal : $propVal;
                            if ($current instanceof stdClass) {
                                $current->$propName = &$isolated;
                                unset($isolated);
                            } else {
                                // @phpstan-ignore property.dynamicName
                                $current->$propName = $isolated;
                            }

                            // @phpstan-ignore property.dynamicName
                            $current = &$current->$propName;
                        } catch (\Throwable $e) {
                            DebugLog::swallowed($e); // @codeCoverageIgnore

                            break;
                        }
                    }
                }
            }
            unset($current);
        }

        return $copy;
    }
}
