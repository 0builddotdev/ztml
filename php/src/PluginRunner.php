<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Shared compile-time and render-time plugin execution (§9).
 */
final class PluginRunner
{
    /**
     * Validate a list of Plugin instances and build the trigger set and cache
     * signature.
     *
     * @param list<Plugin> $plugins
     * @return array{0: list<Plugin>, 1: array<string, true>, 2: list<array{0: list<string>, 1: list<string>, 2: string}>}
     */
    public static function validateAll(array $plugins): array
    {
        $list = [];
        $onSet = [];
        $sig = [];
        foreach ($plugins as $i => $p) {
            if (!$p instanceof Plugin) {
                throw new \InvalidArgumentException('ztml plugin ' . $i . ' must be an instance of Ztml\Plugin');
            }
            $list[] = $p;
            foreach ($p->onSet as $name => $_) {
                $onSet[$name] = true;
            }
            $sig[] = [$p->on, $p->with, $p->version];
        }
        return [$list, $onSet, $sig];
    }

    /**
     * Compute potentially relevant plugins for a start tag in registration order
     * (§9.5), returning [indices, watchedSet].
     *
     * @param array<string, true> $presentSet
     * @param list<Plugin> $plugins
     * @return array{0: list<int>, 1: array<string, true>}
     */
    public static function relevant(array $presentSet, array $plugins): array
    {
        if ($plugins === []) {
            return [[], []];
        }
        $seen = $presentSet;
        $indices = [];
        $watched = [];
        foreach ($plugins as $i => $p) {
            $triggered = false;
            foreach ($p->onSet as $name => $_) {
                if (isset($seen[$name])) {
                    $triggered = true;
                    break;
                }
            }
            if (!$triggered) {
                continue;
            }
            $indices[] = $i;
            foreach ($p->watchedSet as $name => $_) {
                $watched[$name] = true;
                $seen[$name] = true;
            }
        }
        return [$indices, $watched];
    }

    /** Recursively convert ztml values (ZtmlMap/ZtmlList) to PHP arrays. */
    public static function toHostValue(mixed $v): mixed
    {
        if ($v instanceof ZtmlMap) {
            $out = [];
            foreach ($v->entries() as [$k, $val]) {
                $out[$k] = self::toHostValue($val);
            }
            return $out;
        }
        if ($v instanceof ZtmlList) {
            $out = [];
            foreach ($v->items as $item) {
                $out[] = self::toHostValue($item);
            }
            return $out;
        }
        return $v;
    }

    /**
     * Apply the selected plugins in order to an array of attribute entries.
     * Each entry has:
     *   - gap: string
     *   - name: string (written case)
     *   - lower: string (ASCII lowercase; '' for omitted/invisible directives)
     *   - omitted: bool
     *   - text: string (formatted attribute text)
     *   - bare: bool (boolean attribute without =)
     *   - value: mixed (bool(true), decoded string, or host array for complex bind)
     *   - changed: bool
     *   - fromPlugin: bool
     *   - origIndex: int (-1 for plugin-inserted)
     *
     * @param list<array> $attrs
     * @param list<Plugin> $plugins
     * @param list<int> $indices
     * @return list<array>
     */
    public static function apply(string $tagName, array $attrs, array $plugins, array $indices): array
    {
        foreach ($indices as $idx) {
            $p = $plugins[$idx];

            $firstPos = [];
            $anchor = -1;
            $input = [];
            foreach ($attrs as $i => $a) {
                if ($a['omitted'] || $a['lower'] === '') {
                    continue;
                }
                $lower = $a['lower'];
                if (!isset($p->watchedSet[$lower])) {
                    continue;
                }
                if (isset($firstPos[$lower])) {
                    continue; // duplicate static attribute: only first is visible
                }
                $firstPos[$lower] = $i;
                if ($anchor < 0 && isset($p->onSet[$lower])) {
                    $anchor = $i;
                }
                $input[$lower] = $a['value'];
            }
            if ($anchor < 0) {
                continue;
            }

            $out = ($p->run)($tagName, $input);
            if (!is_array($out)) {
                throw new \LogicException('ztml plugin must return an array, got ' . get_debug_type($out));
            }

            // Validate output keys and values; normalize keys to ASCII lowercase.
            $normalized = [];
            foreach ($out as $key => $val) {
                if (!is_string($key)) {
                    throw new \LogicException('ztml plugin returned non-string attribute key');
                }
                $lower = strtolower($key);
                if (!isset($p->watchedSet[$lower])) {
                    throw new \LogicException('ztml plugin returned undeclared attribute: ' . $key);
                }
                if ($val !== null && !is_bool($val) && !is_string($val)) {
                    // A list or map may be returned only if unchanged by content (§9.4).
                    if (!is_array($val) || !isset($firstPos[$lower]) || !is_array($attrs[$firstPos[$lower]]['value']) || $attrs[$firstPos[$lower]]['value'] !== $val) {
                        throw new \LogicException('ztml plugin returned invalid value type ' . get_debug_type($val) . ' for attribute: ' . $key);
                    }
                }
                $normalized[$lower] = $val;
            }

            $anchorRemoved = false;
            foreach ($firstPos as $lower => $pos) {
                $hasKey = array_key_exists($lower, $normalized);
                $newVal = $hasKey ? $normalized[$lower] : null;
                if (!$hasKey || $newVal === null || $newVal === false) {
                    $attrs[$pos]['omitted'] = true;
                    $attrs[$pos]['text'] = '';
                    $attrs[$pos]['bare'] = false;
                    if ($pos === $anchor) {
                        $anchorRemoved = true;
                    }
                    // Removing the first occurrence also removes later duplicates (§9.2).
                    $count = count($attrs);
                    for ($j = $pos + 1; $j < $count; $j++) {
                        if (!$attrs[$j]['omitted'] && $attrs[$j]['lower'] === $lower) {
                            $attrs[$j]['omitted'] = true;
                            $attrs[$j]['text'] = '';
                            $attrs[$j]['bare'] = false;
                        }
                    }
                    continue;
                }
                if ($attrs[$pos]['value'] === $newVal) {
                    // Unchanged: keep verbatim original text/name/quotes.
                    continue;
                }
                $attrs[$pos]['value'] = $newVal;
                $attrs[$pos]['changed'] = true;
                if ($newVal === true) {
                    $attrs[$pos]['text'] = $attrs[$pos]['name'];
                    $attrs[$pos]['bare'] = true;
                } else {
                    $attrs[$pos]['text'] = $attrs[$pos]['name'] . '="' . Escape::html($newVal) . '"';
                    $attrs[$pos]['bare'] = false;
                }
            }

            $additions = [];
            foreach ($normalized as $lower => $val) {
                if (isset($firstPos[$lower])) {
                    continue;
                }
                if ($val === null || $val === false) {
                    continue;
                }
                $additions[] = [
                    'gap' => ' ',
                    'name' => $lower,
                    'lower' => $lower,
                    'omitted' => false,
                    'text' => $val === true ? $lower : $lower . '="' . Escape::html($val) . '"',
                    'bare' => $val === true,
                    'value' => $val,
                    'changed' => true,
                    'fromPlugin' => true,
                    'origIndex' => -1,
                ];
            }

            if ($additions !== []) {
                if ($anchorRemoved) {
                    $additions[0]['gap'] = $attrs[$anchor]['gap'];
                    array_splice($attrs, $anchor, 1, $additions);
                } else {
                    array_splice($attrs, $anchor + 1, 0, $additions);
                }
            }
        }
        return $attrs;
    }

    /**
     * Assemble a start tag from head, rendered attribute entries, and tail using
     * exact §5.2 gap-stripping and boolean-attribute spacing rules.
     *
     * @param list<array{gap: string, omitted: bool, text: string, bare: bool}> $attrs
     */
    public static function assembleTag(string $head, array $attrs, string $tail): string
    {
        $n = count($attrs);
        $dropSep = [];
        $i = 0;
        while ($i < $n) {
            if (!$attrs[$i]['omitted']) {
                $i++;
                continue;
            }
            $j = $i;
            while ($j + 1 < $n && $attrs[$j + 1]['omitted']) {
                $j++;
            }
            $afterStr = $j + 1 < $n ? $attrs[$j + 1]['gap'] : $tail;
            $follows = $afterStr !== '' && (Scanner::ws($afterStr[0]) || $afterStr[0] === '>');
            if ($follows) {
                $dropSep[$i] = true;
            }
            for ($k = $i + 1; $k <= $j; $k++) {
                $dropSep[$k] = true;
            }
            $i = $j + 1;
        }

        $out = $head;
        $pendingBoolean = false;
        $append = static function (string $s) use (&$out, &$pendingBoolean): void {
            if ($s === '') {
                return;
            }
            if ($pendingBoolean) {
                $c = $s[0];
                if (!Scanner::ws($c) && $c !== '/' && $c !== '>') {
                    $out .= ' ';
                }
                $pendingBoolean = false;
            }
            $out .= $s;
        };

        for ($i = 0; $i < $n; $i++) {
            $a = $attrs[$i];
            if ($a['omitted']) {
                $runStart = $i === 0 || !$attrs[$i - 1]['omitted'];
                if ($runStart && !isset($dropSep[$i])) {
                    $append($a['gap']);
                }
                continue;
            }
            if (!isset($dropSep[$i])) {
                $append($a['gap']);
            }
            $append($a['text']);
            $pendingBoolean = $a['bare'];
        }
        if ($pendingBoolean && $tail !== '' && !Scanner::ws($tail[0]) && $tail[0] !== '/' && $tail[0] !== '>') {
            $out .= ' ';
        }
        $out .= $tail;
        return $out;
    }
}
