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
        return preg_match('//u', $s) === 1;
    }

    /** The length in bytes of the part of $s before the first invalid byte. */
    public static function validLength(string $s): int
    {
        if (self::isValid($s)) {
            return strlen($s);
        }
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $len = self::charLength($s[$i]);
            if (!self::isValid(substr($s, $i, $len))) {
                break;
            }
            $i += $len;
        }
        return $i;
    }

    /** The length in bytes of the character that starts with this byte. */
    public static function charLength(string $first): int
    {
        return $first < "\x80" ? 1 : ($first < "\xE0" ? 2 : ($first < "\xF0" ? 3 : 4));
    }

    /** Number of code points. Input is expected to be valid UTF-8. */
    public static function count(string $s): int
    {
        // Every byte except the continuation bytes 80..BF starts a code point.
        $count = strlen($s);
        foreach (count_chars($s, 1) as $byte => $times) {
            if (($byte & 0xC0) === 0x80) {
                $count -= $times;
            }
        }
        return $count;
    }

    /** Split into an array of single-code-point strings. */
    public static function chars(string $s): array
    {
        $out = [];
        $n = strlen($s);
        for ($i = 0; $i < $n; $i += $len) {
            $len = self::charLength($s[$i]);
            $out[] = substr($s, $i, $len);
        }
        return $out;
    }

    /** Code-point substring: $start code points in, at most $len code points. */
    public static function substr(string $s, int $start, ?int $len = null): string
    {
        $from = self::offset($s, 0, max(0, $start));
        return $len === null ? substr($s, $from) : substr($s, $from, self::offset($s, $from, max(0, $len)) - $from);
    }

    /** The byte offset $count code points after the byte offset $from. */
    private static function offset(string $s, int $from, int $count): int
    {
        $n = strlen($s);
        for (; $count > 0 && $from < $n; $count--) {
            $from += self::charLength($s[$from]);
        }
        return min($from, $n);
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
