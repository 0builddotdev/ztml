<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The JavaScript check for `on*` event-handler attributes (§8.5). Every {{ }}
 * must stand for a complete JavaScript value serialized as JSON. This is
 * security code: it is followed literally and not made "smarter" — a `/` that
 * is not a comment, a backtick, `#!`, `<!--`/`-->` in code before a {{ }} are
 * errors, because telling division from a regex needs a full JS parser.
 */
final class JsCheck
{
    private const LINE_BREAKS = ["\n", "\r", "\u{2028}", "\u{2029}"];

    /**
     * Check every interpolation in an on* attribute value. $interps are the
     * parsed interpolations (with 'node', 'off', 'syntaxError') in order.
     *
     * @return list<array{code: string, offset: int, message: string}>
     */
    public static function check(Source $src, int $vs, int $ve, array $interps): array
    {
        $errors = [];
        $s = $src->text;
        // Decode the value once, remembering each code point's template offset.
        // Problematic raw references (§8.5) are recorded by offset; they make
        // any later {{ }} an error even when they decode to no character.
        $chars = [];
        $offs = [];
        $problemOffsets = [];
        $i = $vs;
        while ($i < $ve) {
            $start = $i;
            $problem = self::problematicReference($s, $i, $ve);
            [$c, $off, $bad, $i] = References::at($s, $i, $ve);
            if ($problem || $bad) {
                $problemOffsets[] = $start;
            }
            if ($bad || $c === '') {
                continue;
            }
            $chars[] = $c;
            $offs[] = $off;
        }

        // Walk the decoded text with a small JS lexer. Each earlier {{ }} counts
        // as a complete value; the state at each {{ }} decides if it is allowed.
        $state = 'code';
        $quote = '';
        $fatal = false;      // an error condition seen before the current {{ }}
        $prevMinus = false;  // a '-' directly before the current {{ }}
        $n = count($chars);
        $j = 0;
        $interpIdx = 0;
        $interpCount = count($interps);
        $problemIdx = 0;
        $problemCount = count($problemOffsets);
        while ($j < $n) {
            $c = $chars[$j];
            // An interpolation starts here (detected by offset, in any state)?
            // Use >= not ===: a `\` in a string skips the next character, and if
            // that is the first `{` of a `{{` the lexer lands just past the
            // start. The interpolation must still be found whatever comes before
            // it (review G1). `{` never changes the lexer state, so the state at
            // the position reached is the state at the interpolation's start.
            if ($interpIdx < $interpCount && $offs[$j] >= $interps[$interpIdx]['start']) {
                $interp = $interps[$interpIdx];
                while ($problemIdx < $problemCount && $problemOffsets[$problemIdx] < $interp['start']) {
                    $fatal = true;
                    $problemIdx++;
                }
                if ($state !== 'code' || $fatal || $prevMinus) {
                    $errors[] = ['code' => 'invalid-interpolation', 'offset' => $interp['start'],
                        'message' => '{{ }} not in plain JavaScript code'];
                } elseif (!$interp['syntaxError'] && empty($interp['unclosed'])
                    && !self::endsWithJson($interp['node'])) {
                    // The | json rule needs a complete expression (§8.5; review
                    // H3). An unclosed or syntactically broken interpolation is a
                    // syntax-error, not an invalid-interpolation; the place check
                    // above still applies to it.
                    $errors[] = ['code' => 'invalid-interpolation', 'offset' => $interp['start'],
                        'message' => '{{ }} in an on* attribute needs | json'];
                }
                $interpIdx++;
                // Skip the whole {{ ... }}; it counts as a complete value.
                while ($j < $n && $offs[$j] < $interp['end']) {
                    $j++;
                }
                $prevMinus = false;
                continue;
            }
            $prevMinus = false;
            if ($state === 'string') {
                if (in_array($c, self::LINE_BREAKS, true)) {
                    $fatal = true; // line break in a string, even after a backslash
                    $state = 'code';
                } elseif ($c === '\\') {
                    $j++; // skip the escaped character
                    if ($j < $n && in_array($chars[$j], self::LINE_BREAKS, true)) {
                        $fatal = true;
                        $state = 'code';
                    }
                } elseif ($c === $quote) {
                    $state = 'code';
                }
                $j++;
                continue;
            }
            if ($state === 'line') {
                if (in_array($c, self::LINE_BREAKS, true)) {
                    $state = 'code';
                }
                $j++;
                continue;
            }
            if ($state === 'block') {
                if ($c === '*' && $j + 1 < $n && $chars[$j + 1] === '/') {
                    $state = 'code';
                    $j += 2;
                    continue;
                }
                $j++;
                continue;
            }
            // code
            if ($c === "'" || $c === '"') {
                $state = 'string';
                $quote = $c;
            } elseif ($c === '`') {
                $fatal = true;
            } elseif ($c === '/') {
                if ($j + 1 < $n && $chars[$j + 1] === '/') {
                    $state = 'line';
                    $j++;
                } elseif ($j + 1 < $n && $chars[$j + 1] === '*') {
                    $state = 'block';
                    $j++;
                } else {
                    $fatal = true; // division or regex: not distinguishable
                }
            } elseif ($c === '#' && $j + 1 < $n && $chars[$j + 1] === '!') {
                $fatal = true;
            } elseif ($c === '<' && self::ahead($chars, $j, '!--')) {
                $fatal = true;
            } elseif ($c === '-' && self::ahead($chars, $j, '->')) {
                $fatal = true;
            } elseif ($c === '-') {
                $prevMinus = true;
            }
            $j++;
        }
        // Fail safe (review G1): every interpolation of the attribute must have
        // been checked. If one was not, the lexer missed it — an engine bug that
        // could let unchecked code through, so throw rather than report "no
        // errors". With the >= detection above this is unreachable.
        if ($interpIdx < $interpCount) {
            throw new \LogicException('JsCheck: an interpolation was not checked');
        }
        return $errors;
    }

    /** Whether the code points after $j spell $word (without consuming). */
    private static function ahead(array $chars, int $j, string $word): bool
    {
        $len = strlen($word);
        if ($j + 1 + $len > count($chars)) {
            return false;
        }
        for ($k = 0; $k < $len; $k++) {
            if ($chars[$j + 1 + $k] !== $word[$k]) {
                return false;
            }
        }
        return true;
    }

    /** The last filter is `json` and not wrapped in parentheses (§8.5). */
    private static function endsWithJson(array $node): bool
    {
        if ($node['kind'] !== 'pipe' || $node['filters'] === []) {
            return false;
        }
        $last = $node['filters'][count($node['filters']) - 1];
        return $last['name'] === 'json';
    }

    /**
     * Whether the raw text at $i starts a reference that browsers may decode
     * unsafely (§8.5): an unsupported reference, a `&#` that does not start a
     * supported one, or `&quot`/`&lt`/`&gt`/`&amp` (all lower or all upper)
     * not followed by `;`, a letter, a digit or `=`.
     */
    private static function problematicReference(string $s, int $i, int $end): bool
    {
        if ($s[$i] !== '&') {
            return false;
        }
        $j = $i + 1;
        if ($j < $end && $s[$j] === '#') {
            // A numeric reference must be supported (§6.4) to be safe.
            $k = $j + 1;
            $hex = false;
            if ($k < $end && ($s[$k] === 'x' || $s[$k] === 'X')) {
                $hex = true;
                $k++;
            }
            $ds = $k;
            $val = 0;
            $tooBig = false;
            while ($k < $end) {
                $d = self::digit($s[$k], $hex);
                if ($d < 0) {
                    break;
                }
                if (!$tooBig) {
                    $val = $val * ($hex ? 16 : 10) + $d;
                    if ($val > 0x10FFFF) {
                        $tooBig = true;
                    }
                }
                $k++;
            }
            if ($k === $ds || $k >= $end || $s[$k] !== ';') {
                return true; // no digits or no ';'
            }
            return $tooBig || $val === 0 || ($val >= 0x80 && $val <= 0x9F)
                || ($val >= 0xD800 && $val <= 0xDFFF) || $val > 0x10FFFF;
        }
        if ($j < $end && self::letter($s[$j])) {
            $k = $j + 1;
            while ($k < $end && (self::letter($s[$k]) || self::digit($s[$k], false) >= 0)) {
                $k++;
            }
            $name = substr($s, $j, $k - $j);
            $lower = strtolower($name);
            if ($k < $end && $s[$k] === ';') {
                // A complete named reference: safe only if supported (§6.4).
                return !in_array($lower, ['lt', 'gt', 'amp', 'quot', 'apos'], true);
            }
            // No ';': the four entity prefixes are unsafe unless followed by a
            // letter, digit or '=' (which make them a longer name / assignment).
            if ((in_array($lower, ['quot', 'lt', 'gt', 'amp'], true) && $name === $lower)
                || in_array($name, ['QUOT', 'LT', 'GT', 'AMP'], true)) {
                if ($k >= $end) {
                    return true;
                }
                $next = $s[$k];
                return !(self::letter($next) || self::digit($next, false) >= 0 || $next === '=');
            }
            return false;
        }
        return false;
    }

    private static function letter(string $c): bool
    {
        return ($c >= 'A' && $c <= 'Z') || ($c >= 'a' && $c <= 'z');
    }

    private static function digit(string $c, bool $hex): int
    {
        if ($c >= '0' && $c <= '9') {
            return ord($c) - 48;
        }
        if ($hex) {
            if ($c >= 'a' && $c <= 'f') {
                return ord($c) - 87;
            }
            if ($c >= 'A' && $c <= 'F') {
                return ord($c) - 55;
            }
        }
        return -1;
    }
}