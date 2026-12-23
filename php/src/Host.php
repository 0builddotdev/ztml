<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Host binding (§4.2, PHP row): turns PHP values into ztml values.
 *
 * - array for which array_is_list is true → list; any other array → map
 * - JsonSerializable → its result
 * - DateTimeInterface → ISO-8601 string
 * - other object → map of its public properties
 * - int → number (float); non-finite floats and invalid UTF-8 are rejected
 *
 * Map keys (array keys and object property names) are checked for valid UTF-8
 * like values (§4.1). A depth limit stops self-referential structures from
 * exhausting memory. Bad data throws ZtmlDataError, not a template error.
 *
 * The conformance suite does not cover this; php/tests/engine tests it.
 */
final class Host
{
    /** Documented host limit; a deeper value (or a cycle) is rejected (§4.1). */
    public const MAX_DEPTH = 1024;

    public static function bind(mixed $value, int $depth = 0): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            throw new ZtmlDataError('host value nested deeper than ' . self::MAX_DEPTH . ' (possible reference cycle)');
        }
        if ($value === null || is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            if (!Utf8::isValid($value)) {
                throw new ZtmlDataError('host string is not valid UTF-8');
            }
            return $value;
        }
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new ZtmlDataError('host number is not finite');
            }
            return $value;
        }
        if ($value instanceof ZtmlList || $value instanceof ZtmlMap) {
            return $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                $items = [];
                foreach ($value as $item) {
                    $items[] = self::bind($item, $depth + 1);
                }
                return new ZtmlList($items);
            }
            $map = new ZtmlMap();
            foreach ($value as $key => $item) {
                $map->set(self::key((string) $key), self::bind($item, $depth + 1));
            }
            return $map;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if ($value instanceof \JsonSerializable) {
            return self::bind($value->jsonSerialize(), $depth + 1);
        }
        if (is_object($value)) {
            $map = new ZtmlMap();
            foreach (get_object_vars($value) as $key => $item) {
                $map->set(self::key($key), self::bind($item, $depth + 1));
            }
            return $map;
        }
        throw new ZtmlDataError('unsupported host value: ' . get_debug_type($value));
    }

    /** A map key must be valid UTF-8, like a string value (§4.1). */
    private static function key(string $key): string
    {
        if (!Utf8::isValid($key)) {
            throw new ZtmlDataError('host map key is not valid UTF-8');
        }
        return $key;
    }
}
