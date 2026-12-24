<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Host binding (§4.2, PHP row): turns PHP values into ztml values.
 *
 * - array for which array_is_list is true → list; any other array → map
 * - DateTimeInterface → a date with a time (whole seconds, value's time zone)
 * - JsonSerializable → the bound result of jsonSerialize()
 * - backed enum → its value; any other enum is an error
 * - other Traversable (generators, iterators, …) is an error
 * - other object → map of its public properties; with none it is an error
 *   unless it is a stdClass
 * - int → number (float); an integer outside ±(2^53 - 1) is an error
 * - non-finite floats, invalid UTF-8 (values and keys), resources and closures
 *   are errors
 *
 * Every error says where it is in the data (e.g. `posts[1].author`) and is a
 * ZtmlDataError, not a template error (§4.1). Data that contains itself is an
 * error; the same object/array in several places is allowed (see HostState).
 * A documented depth limit (MAX_DEPTH) still guards very deep finite data.
 *
 * The conformance suite does not cover this; php/tests/engine tests it.
 */
final class Host
{
    /** Documented host limit; a deeper value is rejected (§4.1). Cycles are
     *  caught by path tracking, not by this limit. */
    public const MAX_DEPTH = 1024;

    /** 2^53 - 1: the largest integer a double represents exactly (§4.2). */
    private const MAX_SAFE_INT = 9007199254740991;

    /** Declared public, non-static property names per class (to spot typed
     *  properties that were never initialized). @var array<class-string, list<string>> */
    private static array $publicProps = [];

    public static function bind(mixed $value): mixed
    {
        return self::bindValue($value, '', new HostState(), 0);
    }

    /**
     * $value is by reference so an array element that is a reference keeps its
     * alias into bindArray — that is how a reference cycle is marked in place.
     * $path is the location of $value in the data ('' = the top level).
     */
    private static function bindValue(mixed &$value, string $path, HostState $state, int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new ZtmlDataError('host value nested deeper than ' . self::MAX_DEPTH . ' at ' . self::where($path));
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (!Utf8::isValid($value)) {
                throw new ZtmlDataError('host string is not valid UTF-8 at ' . self::where($path));
            }
            return $value;
        }
        if (is_int($value)) {
            if ($value > self::MAX_SAFE_INT || $value < -self::MAX_SAFE_INT) {
                throw new ZtmlDataError('integer ' . $value . ' is outside ±(2^53 - 1) at ' . self::where($path) . '; pass it as a string');
            }
            return (float) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new ZtmlDataError('host number is not finite at ' . self::where($path));
            }
            return $value;
        }
        if (is_array($value)) {
            return self::bindArray($value, $path, $state, $depth);
        }
        if (is_object($value)) {
            return self::bindObject($value, $path, $state, $depth);
        }
        // Resources, closed resources, and anything else that is not JSON-shaped.
        throw new ZtmlDataError('unsupported host value (' . get_debug_type($value) . ') at ' . self::where($path));
    }

    private static function bindArray(array &$arr, string $path, HostState $state, int $depth): mixed
    {
        // A cycle: this array is (or aliases) one already on the current path,
        // so it carries that ancestor's marker. Markers are path-scoped, so the
        // same array in two sibling places is not a cycle.
        foreach ($state->markers as $marker) {
            if (array_key_exists($marker, $arr)) {
                throw new ZtmlDataError('data contains itself at ' . self::where($path));
            }
        }
        $isList = array_is_list($arr);
        // A unique temporary key, planted through the reference so every alias
        // of this array sees it while we bind its children.
        do {
            $marker = "\0ztml" . $state->markerSeq++;
        } while (array_key_exists($marker, $arr));
        $arr[$marker] = null;
        $state->markers[] = $marker;
        try {
            if ($isList) {
                $items = [];
                foreach ($arr as $key => &$item) {
                    if ($key === $marker) {
                        continue;
                    }
                    $items[] = self::bindValue($item, $path . '[' . $key . ']', $state, $depth + 1);
                }
                unset($item);
                return new ZtmlList($items);
            }
            $map = new ZtmlMap();
            foreach ($arr as $key => &$item) {
                if ($key === $marker) {
                    continue;
                }
                $k = self::key((string) $key, $path);
                $map->set($k, self::bindValue($item, self::childPath($path, $k), $state, $depth + 1));
            }
            unset($item);
            return $map;
        } finally {
            unset($arr[$marker]);
            array_pop($state->markers);
        }
    }

    private static function bindObject(object $value, string $path, HostState $state, int $depth): mixed
    {
        // Table order (§4.2): DateTimeInterface, JsonSerializable, enum,
        // Traversable, other object.
        if ($value instanceof \DateTimeInterface) {
            return self::date($value, $path);
        }
        if ($value instanceof \JsonSerializable) {
            return self::bindShared($value, $path, $state, function () use ($value, $path, $state, $depth): mixed {
                $result = $value->jsonSerialize();
                return self::bindValue($result, $path, $state, $depth + 1);
            });
        }
        if ($value instanceof \UnitEnum) {
            if ($value instanceof \BackedEnum) {
                $v = $value->value;
                return self::bindValue($v, $path, $state, $depth);
            }
            throw new ZtmlDataError('enum ' . $value::class . ' has no backing value at ' . self::where($path));
        }
        if ($value instanceof \Traversable) {
            throw new ZtmlDataError('unsupported host value (' . $value::class . ', Traversable) at ' . self::where($path));
        }
        if ($value instanceof \Closure) {
            throw new ZtmlDataError('unsupported host value (Closure) at ' . self::where($path));
        }
        if ($value instanceof ZtmlList) {
            return self::bindShared($value, $path, $state, function () use ($value, $path, $state, $depth): ZtmlList {
                $items = [];
                foreach ($value->items as $i => $item) {
                    $items[] = self::bindValue($item, $path . '[' . $i . ']', $state, $depth + 1);
                }
                return new ZtmlList($items);
            });
        }
        if ($value instanceof ZtmlMap) {
            return self::bindShared($value, $path, $state, function () use ($value, $path, $state, $depth): ZtmlMap {
                $map = new ZtmlMap();
                foreach ($value->entries() as [$k, $item]) {
                    $map->set(self::key($k, $path), self::bindValue($item, self::childPath($path, $k), $state, $depth + 1));
                }
                return $map;
            });
        }
        return self::bindShared($value, $path, $state, function () use ($value, $path, $state, $depth): ZtmlMap {
            return self::bindProps($value, $path, $state, $depth);
        });
    }

    /**
     * Bind an object that recurses into other values, with cycle detection and
     * memoization. The object is on the path only while its children bind, so a
     * second occurrence elsewhere is fine; a finished object binds once.
     *
     * The object is held in $state->objects for the whole conversion: PHP reuses
     * spl_object_id as soon as an object is freed, and the temporary object a
     * jsonSerialize() returns is freed right after it is bound. Without holding
     * it, the next object could get that id and inherit this one's memoized value
     * (or be mistaken for it on the path). Every id used as a key here names an
     * object kept alive in $state->objects until bind() finishes.
     */
    private static function bindShared(object $value, string $path, HostState $state, callable $bind): mixed
    {
        $id = spl_object_id($value);
        if (isset($state->objectIds[$id])) {
            throw new ZtmlDataError('data contains itself at ' . self::where($path));
        }
        if (array_key_exists($id, $state->memo)) {
            return $state->memo[$id];
        }
        $state->objects[$id] = $value;
        $state->objectIds[$id] = true;
        try {
            $bound = $bind();
        } finally {
            unset($state->objectIds[$id]);
        }
        $state->memo[$id] = $bound;
        return $bound;
    }

    /** Other object → map of its public properties (§4.2). */
    private static function bindProps(object $value, string $path, HostState $state, int $depth): ZtmlMap
    {
        // get_object_vars from outside the class sees only public properties,
        // and omits typed properties that were never initialized.
        $vars = get_object_vars($value);
        foreach (self::publicProps($value::class) as $name) {
            if (!array_key_exists($name, $vars)) {
                $prop = new \ReflectionProperty($value, $name);
                $problem = $prop->isVirtual() && !$prop->hasHook(\PropertyHookType::Get)
                    ? ' can only be set, not read, at ' : ' is not initialized at ';
                throw new ZtmlDataError('property ' . $name . $problem . self::childPath($path, $name));
            }
        }
        if ($vars === [] && !($value instanceof \stdClass)) {
            throw new ZtmlDataError('object ' . $value::class . ' has no public properties at ' . self::where($path));
        }
        $map = new ZtmlMap();
        foreach ($vars as $key => &$item) {
            // A name such as "17", as json_decode gives it, is an int here.
            $k = self::key((string) $key, $path);
            $map->set($k, self::bindValue($item, self::childPath($path, $k), $state, $depth + 1));
        }
        unset($item);
        return $map;
    }

    /** A date with a time (§4.2): whole seconds, the value's time zone, +00:00
     *  for UTC; a year outside 0000..9999 is an error. */
    private static function date(\DateTimeInterface $value, string $path): string
    {
        $year = (int) $value->format('Y');
        if ($year < 0 || $year > 9999) {
            throw new ZtmlDataError('date year ' . $value->format('Y') . ' is outside 0000..9999 at ' . self::where($path));
        }
        // 'P' gives +00:00 for UTC; no 'u', so a fraction of a second is dropped.
        return $value->format('Y-m-d\TH:i:sP');
    }

    /** Declared public, non-static property names of a class, cached. */
    private static function publicProps(string $class): array
    {
        if (!isset(self::$publicProps[$class])) {
            $names = [];
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
                if (!$prop->isStatic()) {
                    $names[] = $prop->getName();
                }
            }
            self::$publicProps[$class] = $names;
        }
        return self::$publicProps[$class];
    }

    /** A map key must be valid UTF-8, like a string value (§4.1). */
    private static function key(string $key, string $path): string
    {
        if (!Utf8::isValid($key)) {
            throw new ZtmlDataError('host map key is not valid UTF-8 at ' . self::where($path));
        }
        return $key;
    }

    /** The location of a map child: `posts[1].author`, or `["first name"]` for a
     *  key that is not an identifier. */
    private static function childPath(string $path, string $key): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $key) === 1) {
            return $path === '' ? $key : $path . '.' . $key;
        }
        return $path . '["' . str_replace(['\\', '"'], ['\\\\', '\\"'], $key) . '"]';
    }

    private static function where(string $path): string
    {
        return $path === '' ? 'the top level' : $path;
    }
}

