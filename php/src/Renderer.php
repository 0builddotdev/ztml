<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Rendering: evaluates the compiled AST with data and a mode (§4.6) and
 * writes output. No data is stored in the compiled template; each render gets
 * its own scope. The first render error reached is reported (§3).
 *
 * Slice 1 evaluates literals, variables, lookups and grouping. Comparisons,
 * logic, ranges, collection literals and filters are added in slices 2 and 3.
 */
final class Renderer
{
    public function __construct(
        private readonly Source $src,
        private readonly string $mode,
    ) {
    }

    /** @param list<array> $ast */
    public function render(array $ast, ZtmlMap $data, ?array $props): string
    {
        $scope = [];
        if ($props !== null) {
            foreach ($props['names'] as $name) {
                if ($data->has($name)) {
                    $scope[$name] = $data->get($name);
                }
            }
        }
        $out = '';
        foreach ($ast as $node) {
            if ($node['kind'] === 'raw') {
                $out .= substr($this->src->text, $node['start'], $node['end'] - $node['start']);
            } else {
                $value = $this->eval($node['node'], $scope);
                $out .= $this->output($value, $node);
            }
        }
        return $out;
    }

    private function output(mixed $value, array $node): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return Escape::html($value);
        }
        if (is_float($value)) {
            return Number::toString($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        // list or map (§4.5)
        if ($this->mode === 'strict') {
            throw $this->src->error('not-printable', $node['off'], 'cannot print a list or map in strict mode');
        }
        return '';
    }

    private function eval(array $node, array $scope): mixed
    {
        switch ($node['kind']) {
            case 'lit':
                return $node['value'];
            case 'var':
                if (array_key_exists($node['name'], $scope)) {
                    return $scope[$node['name']];
                }
                if ($this->mode === 'strict') {
                    throw $this->src->error('missing-value', $node['off'], 'missing value: ' . $node['name']);
                }
                return null;
            case 'group':
                return $this->eval($node['inner'], $scope);
            case 'postfix':
                return $this->evalPostfix($node, $scope);
            default:
                throw new \RuntimeException('expression not implemented in this slice: ' . $node['kind']);
        }
    }

    private function evalPostfix(array $node, array $scope): mixed
    {
        $head = $node['head'];
        $primary = $node['primary'];
        if ($primary['kind'] === 'var') {
            $present = array_key_exists($primary['name'], $scope);
            $value = $present ? $scope[$primary['name']] : null;
            $missing = !$present;
        } else {
            $value = $this->eval($primary, $scope);
            $missing = false;
        }
        if ($node['primaryOptional'] && ($missing || $value === null)) {
            return null;
        }
        if ($missing) {
            if ($this->mode === 'strict') {
                throw $this->src->error('missing-value', $head, 'missing value: ' . $primary['name']);
            }
            $value = null;
        }
        foreach ($node['steps'] as $step) {
            if ($step['op'] === 'index') {
                $key = $this->eval($step['key'], $scope);
            } else {
                $key = $step['key'];
            }
            [$value, $missing] = self::lookup($value, $key, $step['op']);
            if ($step['optional'] && ($missing || $value === null)) {
                return null;
            }
            if ($missing) {
                if ($this->mode === 'strict') {
                    throw $this->src->error('missing-value', $head, 'missing lookup');
                }
                $value = null;
            }
        }
        return $value;
    }

    /**
     * A lookup (§4.3). Returns [value, missing]. Built-in properties need a
     * dot; a map key wins over a built-in property.
     *
     * @return array{0: mixed, 1: bool}
     */
    public static function lookup(mixed $value, mixed $key, string $op): array
    {
        if ($op === 'dot') {
            if ($value instanceof ZtmlMap) {
                if ($value->has($key)) {
                    return [$value->get($key), false];
                }
                if ($key === 'size') {
                    return [(float) $value->count(), false];
                }
                return [null, true];
            }
            if ($value instanceof ZtmlList) {
                $n = $value->count();
                if ($key === 'size') {
                    return [(float) $n, false];
                }
                if ($key === 'first') {
                    return $n > 0 ? [$value->items[0], false] : [null, true];
                }
                if ($key === 'last') {
                    return $n > 0 ? [$value->items[$n - 1], false] : [null, true];
                }
                return [null, true];
            }
            if (is_string($value)) {
                if ($key === 'size') {
                    return [(float) Utf8::count($value), false];
                }
                return [null, true];
            }
            return [null, true];
        }
        // Bracket lookup.
        if (is_string($key) && $value instanceof ZtmlMap) {
            return $value->has($key) ? [$value->get($key), false] : [null, true];
        }
        if (is_float($key) && $value instanceof ZtmlList) {
            if (floor($key) !== $key) {
                return [null, true]; // fractional index
            }
            $n = $value->count();
            if ($key >= $n || $key < -$n) {
                return [null, true];
            }
            $idx = (int) $key;
            if ($idx < 0) {
                $idx += $n;
            }
            return [$value->items[$idx], false];
        }
        return [null, true];
    }
}
