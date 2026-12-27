<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Core filters (§5.5). The arity table drives the compile-time unknown-filter
 * and wrong-arity checks (§5.4); evaluation is filled in slice 3.
 */
final class Filters
{
    /** name => [minArgs, maxArgs] */
    public const ARITY = [
        'abs' => [0, 0], 'append' => [1, 1], 'capitalize' => [0, 0], 'ceil' => [0, 0],
        'compact' => [0, 0], 'concat' => [1, 1], 'date' => [1, 1], 'default' => [1, 1],
        'divided_by' => [1, 1], 'downcase' => [0, 0], 'first' => [0, 0], 'floor' => [0, 0],
        'join' => [0, 1], 'json' => [0, 0], 'last' => [0, 0], 'lstrip' => [0, 0],
        'map' => [1, 1], 'minus' => [1, 1], 'modulo' => [1, 1], 'plus' => [1, 1],
        'prepend' => [1, 1], 'remove' => [1, 1], 'replace' => [2, 2], 'reverse' => [0, 0],
        'round' => [0, 1], 'rstrip' => [0, 0], 'size' => [0, 0], 'slice' => [1, 2],
        'sort' => [0, 1], 'split' => [1, 1], 'strip' => [0, 0], 'sum' => [0, 1],
        'times' => [1, 1], 'to_string' => [0, 0], 'truncate' => [1, 2],
        'truncatewords' => [1, 2], 'uniq' => [0, 0], 'upcase' => [0, 0],
        'url_encode' => [0, 0], 'where' => [1, 2],
    ];

    /** Host filters (§10): name => [minArgs, maxArgs] */
    public const HOST_ARITY = [
        'url' => [0, 0],
        'asset' => [0, 0],
        't' => [0, 1],
    ];

    /**
     * Validate, deduplicate and sort enabled host filter names (§10.1).
     *
     * @return list<string>
     */
    public static function normalizeHostFilterNames(array $filters): array
    {
        $set = [];
        foreach ($filters as $i => $name) {
            if (!is_string($name) || !isset(self::HOST_ARITY[$name])) {
                throw new \InvalidArgumentException('unknown host filter at index ' . $i . ' (allowed: url, asset, t)');
            }
            $set[$name] = true;
        }
        $names = array_keys($set);
        sort($names, SORT_STRING);
        return $names;
    }

    /**
     * Validate the name => callable map passed to Views::__construct (§10).
     *
     * @return array<string, callable>
     */
    public static function validateViewsFilters(array $filters): array
    {
        foreach ($filters as $name => $fn) {
            if (!is_string($name) || !isset(self::HOST_ARITY[$name])) {
                throw new \InvalidArgumentException('unknown host filter: ' . (is_string($name) ? $name : get_debug_type($name)));
            }
            if (!is_callable($fn)) {
                throw new \InvalidArgumentException('host filter "' . $name . '" must be callable, got ' . get_debug_type($fn));
            }
        }
        return $filters;
    }

    /**
     * Resolve per-render host filter callables against the compiled filter names
     * (§10.2). Missing callables for enabled filters fail upfront; valid extra
     * callables for non-enabled filters are ignored.
     *
     * @param list<string> $enabledFilters
     * @return array<string, callable>
     */
    public static function resolveHostCallables(array $enabledFilters, array $provided): array
    {
        foreach ($provided as $name => $fn) {
            if (!is_string($name) || !isset(self::HOST_ARITY[$name])) {
                throw new \InvalidArgumentException('unknown host filter: ' . (is_string($name) ? $name : get_debug_type($name)));
            }
            if ($fn !== null && !is_callable($fn)) {
                throw new \InvalidArgumentException('host filter "' . $name . '" must be callable, got ' . get_debug_type($fn));
            }
        }
        $active = [];
        foreach ($enabledFilters as $name) {
            if (!array_key_exists($name, $provided) || !is_callable($provided[$name])) {
                throw new \InvalidArgumentException('host filter "' . $name . '" is enabled but no callable was supplied for this render');
            }
            $active[$name] = $provided[$name];
        }
        return $active;
    }

    /**
     * Apply a host filter (§10.3, §10.4). Arguments are already evaluated left
     * to right by the pipe.
     *
     * @param list<mixed> $args
     */
    public static function applyHost(string $name, mixed $input, array $args, callable $fn, int $off, Source $src): mixed
    {
        if ($input === null) {
            return null;
        }
        if (!is_string($input)) {
            throw $src->error('type-error', $off, $name . ' needs a string');
        }
        $params = null;
        if ($name === 't') {
            $params = [];
            if (array_key_exists(0, $args)) {
                $map = $args[0];
                if (!$map instanceof ZtmlMap) {
                    throw $src->error('type-error', $off, 't expects a map of scalar values');
                }
                foreach ($map->entries() as [$k, $v]) {
                    if ($v instanceof ZtmlList || $v instanceof ZtmlMap) {
                        throw $src->error('type-error', $off, 't parameter values must be scalar');
                    }
                    $params[$k] = $v;
                }
            }
        }
        try {
            $result = $name === 't' ? $fn($input, $params) : $fn($input);
        } catch (\Exception $e) {
            throw $src->error('value-error', $off, $e->getMessage(), $e);
        }
        if (!is_string($result)) {
            throw new \LogicException('host filter "' . $name . '" must return a string, got ' . get_debug_type($result));
        }
        if (!Utf8::isValid($result)) {
            throw new \LogicException('host filter "' . $name . '" returned invalid UTF-8');
        }
        return $result;
    }

    public static function exists(string $name, array $hostFilters = []): bool
    {
        return isset(self::ARITY[$name]) || (isset(self::HOST_ARITY[$name]) && in_array($name, $hostFilters, true));
    }

    public static function accepts(string $name, int $argc, array $hostFilters = []): bool
    {
        if (isset(self::ARITY[$name])) {
            [$min, $max] = self::ARITY[$name];
            return $argc >= $min && $argc <= $max;
        }
        if (isset(self::HOST_ARITY[$name]) && in_array($name, $hostFilters, true)) {
            [$min, $max] = self::HOST_ARITY[$name];
            return $argc >= $min && $argc <= $max;
        }
        return false;
    }

    /** The six ASCII whitespace characters (§5.5), no others. */
    private const ASCII_WS = " \t\n\r\x0B\x0C";

    /**
     * Apply a filter (§5.5). Arguments are already evaluated left to right by
     * the pipe. Types are checked before any value-error; nil propagates
     * (except default/json) after arguments are evaluated, without checks.
     *
     * @param list<mixed> $args
     */
    public static function apply(string $name, mixed $input, array $args, int $off, Source $src, string $mode): mixed
    {
        if ($name !== 'default' && $name !== 'json' && $input === null) {
            return null;
        }
        $type = static fn(string $msg): never => throw $src->error('type-error', $off, $msg);
        $value = static fn(string $msg): never => throw $src->error('value-error', $off, $msg);
        $num = static fn(mixed $v): bool => is_float($v);
        $str = static fn(mixed $v): bool => is_string($v);
        $safe = static fn(mixed $v): bool => is_float($v) && Number::isSafeInteger($v);
        $finite = static function (float $r) use ($value, $name): float {
            if (!is_finite($r)) {
                $value($name . ' result is not finite');
            }
            return $r;
        };

        switch ($name) {
            case 'default':
                return $input === null ? $args[0] : $input;
            case 'json':
                return Json::encode($input);

            case 'abs':
                if (!$num($input)) {
                    $type('abs needs a number');
                }
                return abs($input) == 0 ? 0.0 : abs($input);
            case 'ceil':
                if (!$num($input)) {
                    $type('ceil needs a number');
                }
                return ceil($input);
            case 'floor':
                if (!$num($input)) {
                    $type('floor needs a number');
                }
                return floor($input);
            case 'plus':
            case 'minus':
            case 'times':
                if (!$num($input) || !$num($args[0])) {
                    $type($name . ' needs two numbers');
                }
                return $finite(match ($name) {
                    'plus' => $input + $args[0],
                    'minus' => $input - $args[0],
                    'times' => $input * $args[0],
                });
            case 'divided_by':
                if (!$num($input) || !$num($args[0])) {
                    $type('divided_by needs two numbers');
                }
                if ($args[0] == 0) {
                    $value('division by zero');
                }
                return $finite($input / $args[0]);
            case 'modulo':
                if (!$num($input) || !$num($args[0])) {
                    $type('modulo needs two numbers');
                }
                if ($args[0] == 0) {
                    $value('modulo by zero');
                }
                return $finite(fmod($input, $args[0]));
            case 'round':
                if (!$num($input)) {
                    $type('round needs a number');
                }
                // A written nil is a type-error; only an absent argument defaults (§5.5).
                $precision = array_key_exists(0, $args) ? $args[0] : 0.0;
                if (!$safe($precision)) {
                    $type('round precision must be a safe integer');
                }
                if ($precision < -100 || $precision > 100) {
                    $value('round precision outside -100..100');
                }
                return self::exactRound($input, (int) $precision);

            case 'append':
                if (!$str($input) || !$str($args[0])) {
                    $type('append needs two strings');
                }
                return $input . $args[0];
            case 'prepend':
                if (!$str($input) || !$str($args[0])) {
                    $type('prepend needs two strings');
                }
                return $args[0] . $input;
            case 'capitalize':
                if (!$str($input)) {
                    $type('capitalize needs a string');
                }
                return Unicode::capitalize($input);
            case 'downcase':
                if (!$str($input)) {
                    $type('downcase needs a string');
                }
                return Unicode::downcase($input);
            case 'upcase':
                if (!$str($input)) {
                    $type('upcase needs a string');
                }
                return Unicode::upcase($input);
            case 'lstrip':
                if (!$str($input)) {
                    $type('lstrip needs a string');
                }
                return ltrim($input, self::ASCII_WS);
            case 'rstrip':
                if (!$str($input)) {
                    $type('rstrip needs a string');
                }
                return rtrim($input, self::ASCII_WS);
            case 'strip':
                if (!$str($input)) {
                    $type('strip needs a string');
                }
                return trim($input, self::ASCII_WS);
            case 'remove':
                if (!$str($input) || !$str($args[0])) {
                    $type('remove needs two strings');
                }
                return $args[0] === '' ? $input : str_replace($args[0], '', $input);
            case 'replace':
                if (!$str($input) || !$str($args[0]) || !$str($args[1])) {
                    $type('replace needs three strings');
                }
                if ($args[0] === '') {
                    return preg_replace_callback('/./us', static fn(array $m): string => $args[1] . $m[0], $input) . $args[1];
                }
                return str_replace($args[0], $args[1], $input);
            case 'split':
                if (!$str($input) || !$str($args[0])) {
                    $type('split needs two strings');
                }
                if ($args[0] === '') {
                    return new ZtmlList($input === '' ? [] : Utf8::chars($input));
                }
                return new ZtmlList(explode($args[0], $input));
            case 'truncate':
                if (!$str($input) || !$safe($args[0]) || (array_key_exists(1, $args) && !$str($args[1]))) {
                    $type('truncate needs a string, a safe integer length and a string ellipsis');
                }
                $ellipsis = array_key_exists(1, $args) ? $args[1] : '...';
                $len = (int) $args[0];
                if (Utf8::count($input) <= $len) {
                    return $input;
                }
                $keep = max(0, $len - Utf8::count($ellipsis));
                return Utf8::substr($input, 0, $keep) . $ellipsis;
            case 'truncatewords':
                if (!$str($input) || !$safe($args[0]) || (array_key_exists(1, $args) && !$str($args[1]))) {
                    $type('truncatewords needs a string, a safe integer count and a string ellipsis');
                }
                $ellipsis = array_key_exists(1, $args) ? $args[1] : '...';
                $words = (int) $args[0];
                $trimmed = trim($input, self::ASCII_WS);
                $parts = $trimmed === '' ? [] : preg_split('/[ \t\n\r\x0B\x0C]+/', $trimmed);
                if (count($parts) <= max(0, $words)) {
                    return $input;
                }
                return implode(' ', array_slice($parts, 0, max(0, $words))) . $ellipsis;
            case 'url_encode':
                if (!$str($input)) {
                    $type('url_encode needs a string');
                }
                return rawurlencode($input);
            case 'to_string':
                if ($str($input)) {
                    return $input;
                }
                if ($num($input)) {
                    return Number::toString($input);
                }
                if (is_bool($input)) {
                    return $input ? 'true' : 'false';
                }
                $type('to_string needs a string, number or bool');

            case 'size':
                if ($str($input)) {
                    return (float) Utf8::count($input);
                }
                if ($input instanceof ZtmlList) {
                    return (float) $input->count();
                }
                if ($input instanceof ZtmlMap) {
                    return (float) $input->count();
                }
                $type('size needs a string, list or map');
            case 'slice':
                if (!$str($input) && !$input instanceof ZtmlList) {
                    $type('slice needs a string or list');
                }
                if (!$safe($args[0]) || (array_key_exists(1, $args) && !$safe($args[1]))) {
                    $type('slice offset and length must be safe integers');
                }
                $isStr = $str($input);
                $n = $isStr ? Utf8::count($input) : $input->count();
                $offset = (int) $args[0];
                $length = array_key_exists(1, $args) ? (int) $args[1] : 1;
                $start = $offset < 0 ? $n + $offset : $offset;
                if ($start < 0 || $start >= $n || $length <= 0) {
                    return $isStr ? '' : new ZtmlList([]);
                }
                $take = min($n, $start + $length) - $start;
                return $isStr ? Utf8::substr($input, $start, $take) : new ZtmlList(array_slice($input->items, $start, $take));

            case 'first':
                if (!$input instanceof ZtmlList) {
                    $type('first needs a list');
                }
                return $input->count() > 0 ? $input->items[0] : null;
            case 'last':
                if (!$input instanceof ZtmlList) {
                    $type('last needs a list');
                }
                return $input->count() > 0 ? $input->items[$input->count() - 1] : null;
            case 'reverse':
                if (!$input instanceof ZtmlList) {
                    $type('reverse needs a list');
                }
                return new ZtmlList(array_reverse($input->items));
            case 'compact':
                if (!$input instanceof ZtmlList) {
                    $type('compact needs a list');
                }
                return new ZtmlList(array_values(array_filter($input->items, static fn($x) => $x !== null)));
            case 'concat':
                if (!$input instanceof ZtmlList || !$args[0] instanceof ZtmlList) {
                    $type('concat needs two lists');
                }
                return new ZtmlList(array_merge($input->items, $args[0]->items));
            case 'uniq':
                if (!$input instanceof ZtmlList) {
                    $type('uniq needs a list');
                }
                // A hash set on Value::identity keeps the first occurrence of each
                // distinct value in linear time (was pairwise equals, O(n^2); PHP-4).
                $out = [];
                $seen = [];
                foreach ($input->items as $item) {
                    $id = Value::identity($item);
                    if (!isset($seen[$id])) {
                        $seen[$id] = true;
                        $out[] = $item;
                    }
                }
                return new ZtmlList($out);
            case 'join':
                if (!$input instanceof ZtmlList || (array_key_exists(0, $args) && !$str($args[0]))) {
                    $type('join needs a list and a string separator');
                }
                $sep = array_key_exists(0, $args) ? $args[0] : ' ';
                $parts = [];
                foreach ($input->items as $item) {
                    if ($str($item)) {
                        $parts[] = $item;
                    } elseif ($num($item)) {
                        $parts[] = Number::toString($item);
                    } elseif (is_bool($item)) {
                        $parts[] = $item ? 'true' : 'false';
                    } elseif ($item === null) {
                        $parts[] = '';
                    } else {
                        $type('join item is a list or map');
                    }
                }
                return implode($sep, $parts);
            case 'map':
                if (!$input instanceof ZtmlList || !$str($args[0])) {
                    $type('map needs a list and a string key');
                }
                foreach ($input->items as $item) {
                    if (!$item instanceof ZtmlMap) {
                        $type('map item is not a map');
                    }
                }
                $out = [];
                foreach ($input->items as $item) {
                    $out[] = $item->has($args[0]) ? $item->get($args[0]) : null;
                }
                return new ZtmlList($out);
            case 'where':
                if (!$input instanceof ZtmlList || !$str($args[0])) {
                    $type('where needs a list and a string key');
                }
                foreach ($input->items as $item) {
                    if (!$item instanceof ZtmlMap) {
                        $type('where item is not a map');
                    }
                }
                $out = [];
                foreach ($input->items as $item) {
                    $v = $item->has($args[0]) ? $item->get($args[0]) : null;
                    $keep = count($args) >= 2 ? Value::equals($v, $args[1]) : Value::truthy($v);
                    if ($keep) {
                        $out[] = $item;
                    }
                }
                return new ZtmlList($out);
            case 'sort':
                if (!$input instanceof ZtmlList || (array_key_exists(0, $args) && !$str($args[0]))) {
                    $type('sort needs a list and an optional string key');
                }
                return self::sortList($input, array_key_exists(0, $args) ? $args[0] : null, $type);
            case 'sum':
                if (!$input instanceof ZtmlList || (array_key_exists(0, $args) && !$str($args[0]))) {
                    $type('sum needs a list and an optional string key');
                }
                return self::sumList($input, array_key_exists(0, $args) ? $args[0] : null, $type, $finite);
            case 'date':
                if (!$str($input) || !$str($args[0])) {
                    $type('date needs two strings');
                }
                return Date::format($input, $args[0], $off, $src);
        }
        throw new \LogicException('unknown filter reached apply: ' . $name);
    }

    /** Stable ascending sort (§5.5); nil keys last; keys all numbers or all strings. */
    private static function sortList(ZtmlList $input, ?string $key, callable $type): ZtmlList
    {
        $rows = [];
        $kind = null; // 'number' | 'string'
        foreach ($input->items as $i => $item) {
            if ($key !== null) {
                if (!$item instanceof ZtmlMap) {
                    $type('sort item is not a map');
                }
                $k = $item->has($key) ? $item->get($key) : null;
            } else {
                $k = $item;
            }
            if ($k !== null) {
                $t = is_float($k) ? 'number' : (is_string($k) ? 'string' : null);
                if ($t === null) {
                    $type('sort keys must be numbers or strings');
                }
                if ($kind !== null && $kind !== $t) {
                    $type('sort keys mix numbers and strings');
                }
                $kind = $t;
            }
            $rows[] = [$k, $i, $item];
        }
        usort($rows, static function (array $a, array $b): int {
            [$ka, $ia] = $a;
            [$kb, $ib] = $b;
            if ($ka === null && $kb === null) {
                return $ia <=> $ib;
            }
            if ($ka === null) {
                return 1;
            }
            if ($kb === null) {
                return -1;
            }
            // Numbers compare numerically; strings by code point via strcmp, not
            // <=> (PHP would compare two numeric strings as numbers; review G2).
            $c = is_float($ka) ? ($ka <=> $kb) : strcmp($ka, $kb);
            return $c !== 0 ? $c : ($ia <=> $ib);
        });
        return new ZtmlList(array_map(static fn(array $r) => $r[2], $rows));
    }

    /** Sum numbers left to right from 0 (§5.5); all types checked first. */
    private static function sumList(ZtmlList $input, ?string $key, callable $type, callable $finite): float
    {
        $numbers = [];
        foreach ($input->items as $item) {
            if ($key !== null) {
                if (!$item instanceof ZtmlMap) {
                    $type('sum item is not a map');
                }
                $v = $item->has($key) ? $item->get($key) : null;
                if (!is_float($v)) {
                    $type('sum key value is missing or not a number');
                }
                $numbers[] = $v;
            } else {
                if (!is_float($item)) {
                    $type('sum item is not a number');
                }
                $numbers[] = $item;
            }
        }
        $acc = 0.0;
        foreach ($numbers as $n) {
            $acc += $n;
        }
        return $finite($acc);
    }

    /**
     * round (§5.5): round the exact mathematical value of the double to the
     * nearest multiple of 10^(-precision), ties away from zero, then convert to
     * the nearest double (ties to even). Uses bcmath on the double's exact
     * decimal value; multiplying/dividing by powers of ten would round twice.
     */
    private static function exactRound(float $value, int $precision): float
    {
        if ($value == 0) {
            return 0.0;
        }
        $sign = $value < 0 ? -1 : 1;
        // Decompose the double into mantissa * 2^e exactly (big-endian bytes).
        $bytes = pack('E', abs($value));
        $b0 = ord($bytes[0]);
        $b1 = ord($bytes[1]);
        $exp = (($b0 & 0x7F) << 4) | ($b1 >> 4);
        $frac = $b1 & 0x0F;
        for ($i = 2; $i < 8; $i++) {
            $frac = ($frac << 8) | ord($bytes[$i]);
        }
        if ($exp === 0) {
            $mantissa = $frac;
            $e = -1074;
        } else {
            $mantissa = $frac | (1 << 52);
            $e = $exp - 1075;
        }
        // exact = mantissa * 2^e = N / 10^k
        if ($e >= 0) {
            $n = bcmul((string) $mantissa, bcpow('2', (string) $e, 0), 0);
            $k = 0;
        } else {
            $n = bcmul((string) $mantissa, bcpow('5', (string) (-$e), 0), 0);
            $k = -$e;
        }
        if ($sign < 0) {
            $n = '-' . $n;
        }
        $t = $k - $precision;
        if ($t <= 0) {
            $r = bcmul($n, bcpow('10', (string) (-$t), 0), 0);
        } else {
            $div = bcpow('10', (string) $t, 0);
            $q = bcdiv($n, $div, 0); // truncates toward zero
            $rem = bcmod($n, $div, 0); // sign follows n
            $half = bcdiv($div, '2', 0);
            if (bccomp(ltrim($rem, '-'), $half, 0) >= 0) {
                $q = bcadd($q, (string) $sign, 0);
            }
            $r = $q;
        }
        return (float) ($r . 'e' . (-$precision));
    }
}
