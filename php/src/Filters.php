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

    public static function exists(string $name): bool
    {
        return isset(self::ARITY[$name]);
    }

    public static function accepts(string $name, int $argc): bool
    {
        [$min, $max] = self::ARITY[$name];
        return $argc >= $min && $argc <= $max;
    }

    /**
     * Apply a filter. Evaluation is implemented in slice 3; the arity and
     * unknown-filter checks above already run at compile time (§5.4).
     *
     * @param list<mixed> $args
     */
    public static function apply(string $name, mixed $input, array $args, int $off, Source $src, string $mode): mixed
    {
        throw new \RuntimeException('filter not implemented in this slice: ' . $name);
    }
}
