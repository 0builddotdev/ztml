<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Number output (§4.5): ECMAScript Number::toString with radix 10. PHP's own
 * float-to-string conversions are not used: they depend on ini settings and
 * print "1.0E-7" where ECMAScript prints "1e-7".
 *
 * The shortest round-tripping decimal digits are found by trying increasing
 * precision with sprintf("%e") until casting back yields the same double;
 * the digits are then laid out by the ECMAScript algorithm (ECMA-262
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

        // Shortest digits d.ddd and exponent such that abs = d.ddd * 10^exp.
        $digits = '';
        $exp = 0;
        for ($precision = 0; $precision <= 17; $precision++) {
            $repr = sprintf('%.' . $precision . 'e', $abs);
            if ((float) $repr === $abs) {
                // Format: [-]d[.ddd]e[+-]XX
                $mantissa = substr($repr, 0, (int) strpos($repr, 'e'));
                $exp = (int) substr($repr, (int) strpos($repr, 'e') + 1);
                $digits = str_replace('.', '', $mantissa);
                break;
            }
        }
        // A double always round-trips within 17 significant digits.
        $digits = rtrim($digits, '0');
        if ($digits === '') {
            $digits = '0';
        }
        $k = strlen($digits);
        $n = $exp + 1; // abs = digits * 10^(n - k)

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
