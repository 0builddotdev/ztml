<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Number output (§4.5): ECMAScript Number::toString with radix 10. PHP's own
 * float-to-string conversions are not used: they depend on ini settings and
 * print "1.0E-7" where ECMAScript prints "1e-7".
 *
 * The shortest digits that read back as the same double come from
 * sprintf("%.*H", -1), which no ini setting or locale changes. Trying growing
 * precisions isn't enough: next to a power of two, the shortest number isn't
 * always the rounded one (5.684341886080802e-14). The digits are then laid out by the ECMAScript algorithm (ECMA-262
 * §6.1.6.1.20). Only finite numbers reach this code (§4.1).
 */
final class Number
{
    public static function toString(float $value): string
    {
        if ($value == 0.0) {
            return '0'; // covers -0
        }
        $sign = $value < 0 ? '-' : '';
        $abs = abs($value);

        // The shortest digits, with abs = 0.digits * 10^n.
        [$mantissa, $exponent] = explode('E', sprintf('%.*H', -1, $abs)) + [1 => '0'];
        [$whole, $fraction] = explode('.', $mantissa) + [1 => ''];
        $all = $whole . $fraction;
        $digits = ltrim($all, '0');
        $n = strlen($whole) + (int) $exponent - (strlen($all) - strlen($digits));
        $digits = rtrim($digits, '0');
        $k = strlen($digits);

        if ($k <= $n && $n <= 21) {
            return $sign . $digits . str_repeat('0', $n - $k);
        }
        if (0 < $n && $n <= 21) {
            return $sign . substr($digits, 0, $n) . '.' . substr($digits, $n);
        }
        if (-6 < $n && $n <= 0) {
            return $sign . '0.' . str_repeat('0', -$n) . $digits;
        }
        $exponent = $n - 1;
        $e = ($exponent >= 0 ? 'e+' : 'e-') . abs($exponent);
        if ($k === 1) {
            return $sign . $digits . $e;
        }
        return $sign . $digits[0] . '.' . substr($digits, 1) . $e;
    }

    /** A safe integer (§5.5): zero fractional part, within ±(2^53 - 1). */
    public static function isSafeInteger(float $value): bool
    {
        return is_finite($value)
            && floor($value) === $value
            && $value >= -9007199254740991.0
            && $value <= 9007199254740991.0;
    }
}
