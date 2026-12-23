<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Rendering: walks the compiled tree (§5.2) with data and a mode (§4.6) and
 * writes output. No data is stored in the compiled template; each render gets
 * its own scope. The first render error reached is reported (§3).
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
        return $this->renderNodes($ast, $scope);
    }

    private function renderNodes(array $nodes, array $scope): string
    {
        $out = '';
        foreach ($nodes as $node) {
            $out .= $this->renderNode($node, $scope);
        }
        return $out;
    }

    private function renderNode(array $node, array $scope): string
    {
        switch ($node['kind']) {
            case 'raw':
                return substr($this->src->text, $node['start'], $node['end'] - $node['start']);
            case 'text':
                return $this->renderNodes($node['nodes'], $scope);
            case 'interp':
                return $this->output($this->eval($node['node'], $scope), $node);
            case 'attrvalue':
                return $this->renderAttrValue($node, $scope);
            case 'element':
                return $this->renderElement($node, $scope);
            case 'chain':
                return $this->renderChain($node, $scope);
        }
        throw new \RuntimeException('unknown node kind: ' . $node['kind']);
    }

    private function rawBytes(int $a, int $b): string
    {
        return substr($this->src->text, $a, $b - $a);
    }

    /** Render a conditional chain (§5.2): first truthy branch, else the else. */
    private function renderChain(array $node, array $scope): string
    {
        foreach ($node['branches'] as $b) {
            if ($b['condKind'] === 'else') {
                return $this->renderBranch($b, $scope); // fallback
            }
            if ($b['hasFor']) {
                // for … else: render the loop; an empty sequence falls through
                // to the else sibling (§5.2 Loops).
                $result = $this->renderFor($b, $scope);
                if ($result !== '') {
                    return $result;
                }
                continue;
            }
            $cond = $this->eval($b['condExpr'], $scope);
            $take = $b['condKind'] === 'unless' ? !Value::truthy($cond) : Value::truthy($cond);
            if ($take) {
                return $this->renderElementBody($b, $scope);
            }
        }
        return '';
    }

    /** Render one branch element: for loop, then condition, then the element. */
    private function renderBranch(array $node, array $scope): string
    {
        if ($node['hasFor']) {
            return $this->renderFor($node, $scope);
        }
        if ($node['condKind'] === 'if' || $node['condKind'] === 'unless' || $node['condKind'] === 'elsif') {
            $cond = $this->eval($node['condExpr'], $scope);
            $take = $node['condKind'] === 'unless' ? !Value::truthy($cond) : Value::truthy($cond);
            if (!$take) {
                return '';
            }
        }
        return $this->renderElementBody($node, $scope);
    }

    /** The for loop (§5.2 Loops). */
    private function renderFor(array $node, array $scope): string
    {
        $clause = $node['forDir']['clause'];
        $coll = $this->eval($clause['collection'], $scope);
        $items = $this->sequence($coll, $clause['collOff']);
        // limit/offset left to right as written, in the enclosing scope.
        $limit = null;
        $offset = 0;
        foreach ($clause['params'] as $p) {
            $v = $this->eval($p['expr'], $scope);
            if (!is_float($v) || !Number::isSafeInteger($v)) {
                throw $this->src->error('type-error', $p['off'], 'for ' . $p['kind'] . ' must be a safe integer');
            }
            if ($v < 0) {
                throw $this->src->error('value-error', $p['off'], 'for ' . $p['kind'] . ' must be non-negative');
            }
            if ($p['kind'] === 'limit') {
                $limit = (int) $v;
            } else {
                $offset = (int) $v;
            }
        }
        $n = count($items);
        $items = array_slice($items, min($n, $offset));
        if ($limit !== null) {
            $items = array_slice($items, 0, min(count($items), $limit));
        }
        if ($clause['reversed']) {
            $items = array_reverse($items);
        }
        $L = count($items);
        if ($L === 0) {
            return ''; // a following else sibling is rendered by the chain
        }
        $out = '';
        for ($i = 0; $i < $L; $i++) {
            $forloop = new ZtmlMap([
                ['index', (float) ($i + 1)],
                ['index0', (float) $i],
                ['first', $i === 0],
                ['last', $i === $L - 1],
                ['length', (float) $L],
            ]);
            $iterScope = $scope;
            $iterScope[$clause['var']] = $items[$i];
            $iterScope['forloop'] = $forloop;
            if ($node['condKind'] === 'if' || $node['condKind'] === 'unless') {
                $cond = $this->eval($node['condExpr'], $iterScope);
                $take = $node['condKind'] === 'unless' ? !Value::truthy($cond) : Value::truthy($cond);
                if (!$take) {
                    continue;
                }
            }
            $out .= $this->renderElementBody($node, $iterScope);
        }
        return $out;
    }

    /** The sequence a for collection evaluates to (§5.2). */
    private function sequence(mixed $coll, int $off): array
    {
        if ($coll instanceof ZtmlList) {
            return $coll->items;
        }
        if ($coll instanceof ZtmlMap) {
            $items = [];
            foreach ($coll->entries() as [$key, $value]) {
                $items[] = new ZtmlList([$key, $value]);
            }
            return $items;
        }
        if ($coll === null) {
            return [];
        }
        throw $this->src->error('type-error', $off, 'for collection must be a list, map or nil');
    }

    /**
     * Render a directive element once (§5.2): its unit, with the start tag's
     * directives stripped and the content (or data-zt-html) rendered.
     */
    private function renderElementBody(array $node, array $scope): string
    {
        $unit = $this->elementUnit($node, $scope);
        return $unit;
    }

    /** The element's unit rendered once, with template unwrapping if needed. */
    private function elementUnit(array $node, array $scope): string
    {
        if (!$node['isTemplate']) {
            $leading = $this->rawBytes($node['unitStart'], $node['start']);
            $trailing = $this->rawBytes($node['end'], $node['unitEnd']);
            return $leading . $this->elementInner($node, $scope) . $trailing;
        }
        // Directive <template>: output the element unit with the opening and
        // closing tag units removed from inside it; parts of those units that
        // lie outside the element unit stay (§5.2 Whitespace).
        $openUnit = $node['openUnit'];
        $closeUnit = $node['closeUnit'];
        $regions = [];
        $oa = max($openUnit[0], $node['unitStart']);
        $ob = min($openUnit[1], $node['unitEnd']);
        if ($oa < $ob) {
            $regions[] = [$oa, $ob, 'skip'];
        }
        $ca = $node['unitStart'];
        $cb = $node['unitEnd'];
        if ($closeUnit !== null) {
            $ca = max($closeUnit[0], $node['unitStart']);
            $cb = min($closeUnit[1], $node['unitEnd']);
            if ($ca < $cb) {
                $regions[] = [$ca, $cb, 'skip'];
            }
        }
        // The content is the part of the element between the two tag units.
        $contentA = max($node['contentStart'], $ob);
        $contentB = min($node['contentEnd'], $ca);
        if ($contentA <= $contentB) {
            $regions[] = [$contentA, $contentB, 'content'];
        }
        return $this->walkRegions($node['unitStart'], $node['unitEnd'], $regions, $node, $scope);
    }

    /**
     * Walk [$start,$end) emitting raw bytes, skipping 'skip' regions and
     * rendering the 'content' region. Regions may touch but not overlap.
     */
    private function walkRegions(int $start, int $end, array $regions, array $node, array $scope): string
    {
        usort($regions, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $out = '';
        $cursor = $start;
        foreach ($regions as [$a, $b, $kind]) {
            $a = max($a, $start);
            $b = min($b, $end);
            if ($a > $b) {
                continue;
            }
            if ($a > $cursor) {
                $out .= $this->rawBytes($cursor, $a);
            }
            if ($kind === 'content') {
                $out .= $this->elementContent($node, $scope);
                $cursor = max($cursor, $b);
            } elseif ($a < $b) {
                $cursor = $b; // skip region
            }
        }
        if ($cursor < $end) {
            $out .= $this->rawBytes($cursor, $end);
        }
        return $out;
    }

    /** The rendered element: stripped start tag + content + end tag. */
    private function elementInner(array $node, array $scope): string
    {
        $out = $this->renderNodes($node['stripped'], $scope);
        $out .= $this->elementContent($node, $scope);
        if ($node['endTag'] !== null) {
            $out .= $this->rawBytes($node['endTag']['start'], $node['endTag']['end']);
        }
        return $out;
    }

    /** The element content: data-zt-html raw string, or the rendered children. */
    private function elementContent(array $node, array $scope): string
    {
        if ($node['htmlDir'] !== null) {
            $v = $this->eval($node['htmlDir']['expr'], $scope);
            if ($v === null) {
                return '';
            }
            if (!is_string($v)) {
                throw $this->src->error('type-error', $node['htmlDir']['exprOff'], 'data-zt-html needs a string or nil');
            }
            return $v;
        }
        return $this->renderNodes($node['children'], $scope);
    }

    /** Render a standalone directive element (for/condition handled here). */
    private function renderElement(array $node, array $scope): string
    {
        return $this->renderBranch($node, $scope);
    }

    private function output(mixed $value, array $node): string
    {
        return $this->asString($value, $node, true);
    }

    /** The printed form of a value (§4.5); $escape applies §8.1 to strings. */
    private function asString(mixed $value, array $node, bool $escape): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $escape ? Escape::html($value) : $value;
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

    /**
     * Render an attribute value with its URL (§8.3) or CSS (§8.4) check.
     * Literal template bytes are output unchanged (references not decoded);
     * only interpolated values are escaped. The URL check runs on the whole
     * value before escaping, with template '&' marked for the "unclear" rule.
     */
    private function renderAttrValue(array $node, array $scope): string
    {
        $text = $this->src->text;
        // Evaluate each interpolation once; keep the raw value for both forms.
        $values = [];
        foreach ($node['parts'] as $idx => $part) {
            if ($part['kind'] === 'interp') {
                $values[$idx] = $this->eval($part['node'], $scope);
            }
        }
        if ($node['check'] === 'url' && $node['renderCheck']) {
            $checkValue = '';
            $amps = [];
            foreach ($node['parts'] as $idx => $part) {
                if ($part['kind'] === 'raw') {
                    $lit = substr($text, $part['start'], $part['end'] - $part['start']);
                    for ($k = 0; $k < strlen($lit); $k++) {
                        if ($lit[$k] === '&') {
                            $amps[strlen($checkValue) + $k] = true;
                        }
                    }
                    $checkValue .= $lit;
                } else {
                    $checkValue .= $this->asString($values[$idx], $part, false);
                }
            }
            if (AttributeCheck::valueRefused(AttributeCheck::detectScheme($checkValue, $amps))) {
                return 'about:invalid#ztml';
            }
        }
        $out = '';
        foreach ($node['parts'] as $idx => $part) {
            if ($part['kind'] === 'raw') {
                $out .= substr($text, $part['start'], $part['end'] - $part['start']);
            } elseif ($node['check'] === 'css' && is_string($values[$idx])) {
                // CSS (§8.4): a printed string with any other character is refused.
                $out .= AttributeCheck::cssAllowed($values[$idx]) ? Escape::html($values[$idx]) : 'ztml-invalid';
            } else {
                $out .= $this->asString($values[$idx], $part, true);
            }
        }
        return $out;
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
            case 'cmp':
                return $this->evalCmp($node, $scope);
            case 'logic':
                return $this->evalLogic($node, $scope);
            case 'not':
                return !Value::truthy($this->eval($node['inner'], $scope));
            case 'range':
                return $this->evalRange($node, $scope);
            case 'list':
                $items = [];
                foreach ($node['items'] as $item) {
                    $items[] = $this->eval($item, $scope);
                }
                return new ZtmlList($items);
            case 'map':
                $map = new ZtmlMap();
                foreach ($node['entries'] as [$key, $valueExpr]) {
                    $map->set($key, $this->eval($valueExpr, $scope));
                }
                return $map;
            case 'pipe':
                $value = $this->eval($node['input'], $scope);
                foreach ($node['filters'] as $filter) {
                    $args = [];
                    foreach ($filter['args'] as $arg) {
                        $args[] = $this->eval($arg, $scope);
                    }
                    $value = Filters::apply($filter['name'], $value, $args, $filter['off'], $this->src, $this->mode);
                }
                return $value;
            default:
                throw new \RuntimeException('expression not implemented in this slice: ' . $node['kind']);
        }
    }

    private function evalCmp(array $node, array $scope): mixed
    {
        $op = $node['op'];
        $leftEmpty = $node['left']['kind'] === 'empty';
        $rightEmpty = $node['right']['kind'] === 'empty';
        $left = $leftEmpty ? null : $this->eval($node['left'], $scope);
        $right = $rightEmpty ? null : $this->eval($node['right'], $scope);

        if ($op === '==' || $op === '!=') {
            if ($leftEmpty && $rightEmpty) {
                $eq = true;
            } elseif ($leftEmpty) {
                $eq = Value::isEmpty($right);
            } elseif ($rightEmpty) {
                $eq = Value::isEmpty($left);
            } else {
                $eq = Value::equals($left, $right);
            }
            return $op === '==' ? $eq : !$eq;
        }
        if ($op === 'contains') {
            return $this->evalContains($left, $right, $node['off']);
        }
        // Ordering (§5.4): only number/number or string/string.
        if (is_float($left) && is_float($right)) {
            return match ($op) {
                '<' => $left < $right,
                '<=' => $left <= $right,
                '>' => $left > $right,
                '>=' => $left >= $right,
            };
        }
        if (is_string($left) && is_string($right)) {
            $c = $left <=> $right; // UTF-8 byte order is code-point order
            return match ($op) {
                '<' => $c < 0,
                '<=' => $c <= 0,
                '>' => $c > 0,
                '>=' => $c >= 0,
            };
        }
        throw $this->src->error('type-error', $node['off'], 'ordering needs two numbers or two strings');
    }

    private function evalContains(mixed $a, mixed $b, int $off): bool
    {
        if (is_string($a)) {
            if (is_string($b)) {
                return strpos($a, $b) !== false; // "" is a substring of every string
            }
            if ($b === null) {
                return false;
            }
            throw $this->src->error('type-error', $off, 'string contains needs a string or nil');
        }
        if ($a instanceof ZtmlList) {
            foreach ($a->items as $item) {
                if (Value::equals($item, $b)) {
                    return true;
                }
            }
            return false;
        }
        if ($a instanceof ZtmlMap) {
            if (is_string($b)) {
                return $a->has($b);
            }
            if ($b === null) {
                return false;
            }
            throw $this->src->error('type-error', $off, 'map contains needs a string or nil');
        }
        if ($a === null) {
            return false;
        }
        throw $this->src->error('type-error', $off, 'contains needs a string, list, map or nil on the left');
    }

    private function evalLogic(array $node, array $scope): bool
    {
        $left = $this->eval($node['left'], $scope);
        if ($node['op'] === 'and') {
            if (!Value::truthy($left)) {
                return false;
            }
            return Value::truthy($this->eval($node['right'], $scope));
        }
        if (Value::truthy($left)) {
            return true;
        }
        return Value::truthy($this->eval($node['right'], $scope));
    }

    private function evalRange(array $node, array $scope): ZtmlList
    {
        $start = $this->eval($node['start'], $scope);
        $end = $this->eval($node['end'], $scope);
        if (!is_float($start) || !is_float($end)
            || !Number::isSafeInteger($start) || !Number::isSafeInteger($end)) {
            throw $this->src->error('type-error', $node['off'], 'range bounds must be safe integers');
        }
        if ($start > $end) {
            return new ZtmlList([]);
        }
        if ($end - $start + 1 > 10000) {
            throw $this->src->error('limit-exceeded', $node['off'], 'range exceeds 10000 items');
        }
        $items = [];
        for ($v = $start; $v <= $end; $v += 1.0) {
            $items[] = $v;
        }
        return new ZtmlList($items);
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
