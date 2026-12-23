<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Value semantics (§4.1, §4.4, §5.4): type names, truthiness, empty and
 * equality. ztml values are nil (null), bool, number (float), string (UTF-8),
 * ZtmlList and ZtmlMap; there is no integer type.
 */
final class Value
{
    public static function typeName(mixed $v): string
    {
        if ($v === null) {
            return 'nil';
        }
        if (is_bool($v)) {
            return 'bool';
        }
        if (is_float($v)) {
            return 'number';
        }
        if (is_string($v)) {
            return 'string';
        }
        if ($v instanceof ZtmlList) {
            return 'list';
        }
        if ($v instanceof ZtmlMap) {
            return 'map';
        }
        throw new \LogicException('not a ztml value: ' . get_debug_type($v));
    }

    /** Only nil and false are falsy (§4.4). */
    public static function truthy(mixed $v): bool
    {
        return $v !== null && $v !== false;
    }

    /** empty equals "", [] and {} and nothing else (§4.4). */
    public static function isEmpty(mixed $v): bool
    {
        return $v === ''
            || ($v instanceof ZtmlList && $v->count() === 0)
            || ($v instanceof ZtmlMap && $v->count() === 0);
    }

    /** Equality (§5.4): different types are never equal; no coercion. */
    public static function equals(mixed $a, mixed $b): bool
    {
        $ta = self::typeName($a);
        $tb = self::typeName($b);
        if ($ta !== $tb) {
            return false;
        }
        switch ($ta) {
            case 'nil':
                return true;
            case 'bool':
                return $a === $b;
            case 'number':
                return $a === $b; // IEEE-754: -0 == 0, 3 == 3.0
            case 'string':
                return $a === $b; // code points, no normalization
            case 'list':
                if ($a->count() !== $b->count()) {
                    return false;
                }
                foreach ($a->items as $i => $item) {
                    if (!self::equals($item, $b->items[$i])) {
                        return false;
                    }
                }
                return true;
            case 'map':
                if ($a->count() !== $b->count()) {
                    return false;
                }
                foreach ($a->entries() as [$key, $value]) {
                    if (!$b->has($key) || !self::equals($value, $b->get($key))) {
                        return false;
                    }
                }
                return true;
        }
        return false;
    }
}
