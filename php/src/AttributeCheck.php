<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Attribute escaping checks (§8.2–8.4). Names match without regard to ASCII
 * case; the first matching row of §8.2 applies. A static value without {{ }}
 * is never checked or changed.
 */
final class AttributeCheck
{
    public const URL_ALLOWED = ['http', 'https', 'mailto', 'tel'];

    /** Classify an attribute (§8.2): js, srcdoc, animate, url, css or none. */
    public static function classify(string $name, string $element): string
    {
        $lower = strtolower($name);
        if (str_starts_with($lower, 'on')) {
            return 'js';
        }
        if ($lower === 'srcdoc') {
            return 'srcdoc';
        }
        if (in_array($lower, ['by', 'from', 'to', 'values'], true)
            && in_array($element, ['animate', 'set'], true)) {
            return 'animate';
        }
        if (in_array($lower, ['action', 'formaction', 'href', 'src', 'xlink:href'], true)) {
            return 'url';
        }
        if ($lower === 'data' && $element === 'object') {
            return 'url';
        }
        if ($lower === 'style') {
            return 'css';
        }
        return 'none';
    }

    /** Whether a `data-zt-bind:<name>` target is forbidden (§8.2, §5.2). */
    public static function bindForbidden(string $name, string $element): bool
    {
        $check = self::classify($name, $element);
        return $check === 'js' || $check === 'srcdoc' || $check === 'css' || $check === 'animate';
    }

    /**
     * Find the scheme of a value (§8.3). Skip characters up to U+0020 at the
     * start and every TAB/LF/CR anywhere, then read letters, digits, +, -, .
     * until another character or the end. $templateAmps maps byte offsets of
     * '&' written in the template (a data '&' is ordinary and rules a scheme
     * out). Returns ['kind' => scheme|unclear|none|undecided, 'name' => ...].
     *
     * @param array<int, true> $templateAmps
     * @return array{kind: string, name: string}
     */
    public static function detectScheme(string $value, array $templateAmps): array
    {
        $n = strlen($value);
        $i = 0;
        while ($i < $n && ord($value[$i]) <= 0x20) {
            $i++;
        }
        $scheme = '';
        while ($i < $n) {
            $c = $value[$i];
            if ($c === "\t" || $c === "\n" || $c === "\r") {
                $i++;
                continue;
            }
            $o = ord($c);
            $isSchemeChar = ($o >= 0x41 && $o <= 0x5A) || ($o >= 0x61 && $o <= 0x7A)
                || ($o >= 0x30 && $o <= 0x39) || $c === '+' || $c === '-' || $c === '.';
            if ($isSchemeChar) {
                $scheme .= $c;
                $i++;
                continue;
            }
            if ($c === ':') {
                return ['kind' => 'scheme', 'name' => strtolower($scheme)];
            }
            if ($c === '&') {
                return isset($templateAmps[$i])
                    ? ['kind' => 'unclear', 'name' => '']
                    : ['kind' => 'none', 'name' => ''];
            }
            return ['kind' => 'none', 'name' => ''];
        }
        return ['kind' => 'undecided', 'name' => ''];
    }

    /** Whether a compile-time prefix needs a render-time check (§8.3). */
    public static function prefixNeedsRenderCheck(array $result): bool
    {
        return $result['kind'] === 'undecided';
    }

    /** Whether a compile-time prefix is an invalid-interpolation (§8.3). */
    public static function prefixInvalid(array $result): bool
    {
        return $result['kind'] === 'unclear'
            || ($result['kind'] === 'scheme' && $result['name'] === 'javascript');
    }

    /** Whether a whole rendered value is refused (§8.3). */
    public static function valueRefused(array $result): bool
    {
        if ($result['kind'] === 'unclear') {
            return true;
        }
        if ($result['kind'] === 'scheme') {
            return !in_array($result['name'], self::URL_ALLOWED, true);
        }
        return false; // none / undecided: a relative URL, allowed
    }

    /** CSS check (§8.4): only ASCII letters, digits, space and . # % _ -. */
    public static function cssAllowed(string $s): bool
    {
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $c = $s[$i];
            $o = ord($c);
            $ok = ($o >= 0x41 && $o <= 0x5A) || ($o >= 0x61 && $o <= 0x7A)
                || ($o >= 0x30 && $o <= 0x39)
                || $c === ' ' || $c === '.' || $c === '#' || $c === '%' || $c === '_' || $c === '-';
            if (!$ok) {
                return false;
            }
        }
        return true;
    }
}
