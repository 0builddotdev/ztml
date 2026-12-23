<?php

declare(strict_types=1);

namespace Ztml;

/**
 * UTF-8 helpers. ztml strings are sequences of Unicode scalar values (§4.1):
 * code points other than surrogates U+D800..U+DFFF, encoded as valid UTF-8.
 * Lengths and slicing count code points, never bytes or UTF-16 units (§4.3).
 */
final class Utf8
{
    /** Strict UTF-8 validation: rejects overlong forms, surrogates, > U+10FFFF. */
    public static function isValid(string $s): bool
    {
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $b = ord($s[$i]);
            if ($b < 0x80) {
                continue;
            }
            if ($b >= 0xC2 && $b <= 0xDF) {
                $len = 2;
                $cp = $b & 0x1F;
            } elseif ($b >= 0xE0 && $b <= 0xEF) {
                $len = 3;
                $cp = $b & 0x0F;
            } elseif ($b >= 0xF0 && $b <= 0xF4) {
                $len = 4;
                $cp = $b & 0x07;
            } else {
                return false;
            }
            if ($i + $len > $n) {
                return false;
            }
            for ($k = 1; $k < $len; $k++) {
                $c = ord($s[$i + $k]);
                if ($c < 0x80 || $c > 0xBF) {
                    return false;
                }
                $cp = ($cp << 6) | ($c & 0x3F);
            }
            if ($len === 3 && $cp < 0x800) {
                return false;
            }
            if ($len === 4 && $cp < 0x10000) {
                return false;
            }
            if ($cp > 0x10FFFF || ($cp >= 0xD800 && $cp <= 0xDFFF)) {
                return false;
            }
            $i += $len - 1;
        }
        return true;
    }

    /** Number of code points. Input is expected to be valid UTF-8. */
    public static function count(string $s): int
    {
        $n = strlen($s);
        $count = 0;
        for ($i = 0; $i < $n; $i++) {
            if ((ord($s[$i]) & 0xC0) !== 0x80) {
                $count++;
            }
        }
        return $count;
    }

    /** Split into an array of single-code-point strings. */
    public static function chars(string $s): array
    {
        $out = [];
        $n = strlen($s);
        for ($i = 0; $i < $n; $i++) {
            $b = ord($s[$i]);
            $len = $b < 0x80 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4));
            $out[] = substr($s, $i, $len);
            $i += $len - 1;
        }
        return $out;
    }

    /** Code-point substring: $start code points in, at most $len code points. */
    public static function substr(string $s, int $start, ?int $len = null): string
    {
        $chars = self::chars($s);
        $n = count($chars);
        if ($start < 0) {
            $start = 0;
        }
        if ($start >= $n) {
            return '';
        }
        $slice = $len === null ? array_slice($chars, $start) : array_slice($chars, $start, max(0, $len));
        return implode('', $slice);
    }

    /** Encode a Unicode scalar value as UTF-8. */
    public static function encode(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F))
            . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }

    /** The first code point of a non-empty string, as an integer. */
    public static function ord(string $s): int
    {
        $b = ord($s[0]);
        if ($b < 0x80) {
            return $b;
        }
        if ($b < 0xE0) {
            return (($b & 0x1F) << 6) | (ord($s[1]) & 0x3F);
        }
        if ($b < 0xF0) {
            return (($b & 0x0F) << 12) | ((ord($s[1]) & 0x3F) << 6) | (ord($s[2]) & 0x3F);
        }
        return (($b & 0x07) << 18) | ((ord($s[1]) & 0x3F) << 12)
            | ((ord($s[2]) & 0x3F) << 6) | (ord($s[3]) & 0x3F);
    }
}
