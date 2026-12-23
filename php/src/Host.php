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
 * The conformance suite does not cover this; php/tests/engine tests it.
 */
final class Host
{
    public static function bind(mixed $value): mixed
    {
        if ($value === null || is_bool($value) || is_string($value)) {
            if (is_string($value) && !Utf8::isValid($value)) {
                throw new ZtmlError('type-error', 1, 1, 'host string is not valid UTF-8');
            }
            return $value;
        }
        if (is_int($value)) {
            return (float) $value;
        }
        if (is_float($value)) {
            if (!is_finite($value)) {
                throw new ZtmlError('type-error', 1, 1, 'host number is not finite');
            }
            return $value;
        }
        if ($value instanceof ZtmlList || $value instanceof ZtmlMap) {
            return $value;
        }
        if (is_array($value)) {
            if (array_is_list($value)) {
                return new ZtmlList(array_map(self::bind(...), $value));
            }
            $map = new ZtmlMap();
            foreach ($value as $key => $item) {
                $map->set((string) $key, self::bind($item));
            }
            return $map;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format(\DateTimeInterface::ATOM);
        }
        if ($value instanceof \JsonSerializable) {
            return self::bind($value->jsonSerialize());
        }
        if (is_object($value)) {
            $map = new ZtmlMap();
            foreach (get_object_vars($value) as $key => $item) {
                $map->set($key, self::bind($item));
            }
            return $map;
        }
        throw new ZtmlError('type-error', 1, 1, 'unsupported host value: ' . get_debug_type($value));
    }
}
