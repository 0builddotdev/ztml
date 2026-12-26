<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Character references (§6.4). Inside {{ }} and data-zt-* attribute values
 * the supported references stand for their character everywhere, including
 * as operators, quotes and the closing }}. They are decoded once: &amp;lt;
 * is the text &lt;. Any other & is an ordinary character.
 *
 * Supported: &lt; &gt; &amp; &quot; &apos; (lower case), &#n; (decimal) and
 * &#xn; / &#Xn; (hex), unless n is 0, 0x80..0x9F, a surrogate or > 0x10FFFF.
 * A named reference is a letter then letters or digits then ';'. Anything
 * else that looks like &name; or an excluded number is "unsupported".
 */
final class References
{
    private const NAMED = ['lt' => '<', 'gt' => '>', 'amp' => '&', 'quot' => '"', 'apos' => "'"];

    /**
     * Decode one unit at $i within [$i, $end). Returns
     * [char, originalOffset, unsupported, nextIndex]. An unsupported reference
     * produces no character; originalOffset is always the offset of the '&'
     * (or of the character itself when it is not a reference).
     *
     * @return array{0: string, 1: int, 2: bool, 3: int}
     */
    public static function at(string $s, int $i, int $end): array
    {
        if ($s[$i] !== '&') {
            $b = ord($s[$i]);
            $len = $b < 0x80 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4));
            if ($b < 0x80 || $b > 0xF4) {
                $len = 1;
            }
            $len = min($len, $end - $i);
            return [substr($s, $i, $len), $i, false, $i + $len];
        }

        // Named reference: & letter (letter|digit)* ;  (ASCII, locale-free)
        $j = $i + 1;
        if ($j < $end && self::isLetter($s[$j])) {
            $j++;
            while ($j < $end && (self::isLetter($s[$j]) || ($s[$j] >= '0' && $s[$j] <= '9'))) {
                $j++;
            }
            if ($j < $end && $s[$j] === ';') {
                $name = substr($s, $i + 1, $j - $i - 1);
                if (isset(self::NAMED[$name])) {
                    return [self::NAMED[$name], $i, false, $j + 1];
                }
                return ['', $i, true, $j + 1]; // unsupported &name;
            }
            return ['&', $i, false, $i + 1]; // no ';' — ordinary '&'
        }

        // Numeric reference: &# digits ;  or  &#x/X hexdigits ;
        if ($j < $end && $s[$j] === '#') {
            $j++;
            $hex = false;
            if ($j < $end && ($s[$j] === 'x' || $s[$j] === 'X')) {
                $hex = true;
                $j++;
            }
            $digitsStart = $j;
            $n = 0;
            $tooBig = false;
            while ($j < $end) {
                $c = $s[$j];
                $d = self::digitValue($c, $hex);
                if ($d < 0) {
                    break;
                }
                if (!$tooBig) {
                    $n = $n * ($hex ? 16 : 10) + $d;
                    if ($n > 0x10FFFF) {
                        $tooBig = true;
                    }
                }
                $j++;
            }
            if ($j > $digitsStart && $j < $end && $s[$j] === ';') {
                if ($tooBig || $n === 0 || ($n >= 0x80 && $n <= 0x9F)
                    || ($n >= 0xD800 && $n <= 0xDFFF) || $n > 0x10FFFF) {
                    return ['', $i, true, $j + 1]; // excluded number
                }
                return [Utf8::encode($n), $i, false, $j + 1];
            }
            return ['&', $i, false, $i + 1]; // incomplete — ordinary '&'
        }

        return ['&', $i, false, $i + 1];
    }

    /**
     * Decode character references in $s once (§6.4), keeping unsupported
     * references verbatim (matching Go's decode().src).
     */
    public static function decodeText(string $s): string
    {
        if (!str_contains($s, '&')) {
            return $s;
        }
        $out = '';
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            [$ch, , $unsupported, $next] = self::at($s, $i, $len);
            $out .= $unsupported ? substr($s, $i, $next - $i) : $ch;
            $i = $next;
        }
        return $out;
    }

    private static function isLetter(string $c): bool
    {
        return ($c >= 'A' && $c <= 'Z') || ($c >= 'a' && $c <= 'z');
    }

    private static function digitValue(string $c, bool $hex): int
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
