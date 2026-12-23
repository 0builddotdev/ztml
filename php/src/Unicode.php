<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Unicode case mapping (§5.5): the default, locale-independent full case
 * mapping of Unicode 17.0, including unconditional multi-character mappings
 * (ß → SS, İ → i + U+0307). Tables are generated from the official Unicode
 * 17.0 data files by php/tools/gen_unicode.php. PHP's own case functions and
 * intl are not used: they follow a different Unicode version or the locale.
 */
final class Unicode
{
    private static ?array $tables = null;

    private static function tables(): array
    {
        if (self::$tables === null) {
            self::$tables = require __DIR__ . '/unicode_tables.php';
        }
        return self::$tables;
    }

    /** Full uppercase form of a string. */
    public static function upcase(string $s): string
    {
        $upper = self::tables()['upper'];
        $out = '';
        foreach (Utf8::chars($s) as $ch) {
            $cp = Utf8::ord($ch);
            $out .= $upper[$cp] ?? $ch;
        }
        return $out;
    }

    /** Full lowercase form of a string, with the final-sigma rule. */
    public static function downcase(string $s): string
    {
        $t = self::tables();
        $lower = $t['lower'];
        $chars = Utf8::chars($s);
        $cps = array_map(Utf8::ord(...), $chars);
        $n = count($chars);
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $cp = $cps[$i];
            if ($cp === 0x03A3) { // Σ
                $out .= self::isFinalSigma($cps, $i, $t) ? "\u{03C2}" : "\u{03C3}";
                continue;
            }
            $out .= $lower[$cp] ?? $chars[$i];
        }
        return $out;
    }

    /**
     * capitalize (§5.5): upcase of the first code point followed by downcase of
     * the remaining code points, treated as a string of their own.
     */
    public static function capitalize(string $s): string
    {
        if ($s === '') {
            return '';
        }
        $chars = Utf8::chars($s);
        $first = self::upcase($chars[0]);
        $rest = self::downcase(implode('', array_slice($chars, 1)));
        return $first . $rest;
    }

    /**
     * Final sigma (§5.5): Σ becomes ς when the code point next to it on the
     * left exists and is Cased, and the one on the right doesn't exist or isn't
     * Cased. "Next to" skips every Case_Ignorable code point, even if Cased.
     *
     * @param list<int> $cps
     */
    private static function isFinalSigma(array $cps, int $i, array $t): bool
    {
        $cased = $t['cased'];
        $ci = $t['caseIgnorable'];
        $n = count($cps);
        $leftCased = false;
        for ($j = $i - 1; $j >= 0; $j--) {
            if (isset($ci[$cps[$j]])) {
                continue;
            }
            $leftCased = isset($cased[$cps[$j]]);
            break;
        }
        if (!$leftCased) {
            return false;
        }
        for ($j = $i + 1; $j < $n; $j++) {
            if (isset($ci[$cps[$j]])) {
                continue;
            }
            return !isset($cased[$cps[$j]]);
        }
        return true; // nothing on the right
    }
}
