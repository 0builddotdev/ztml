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
        // strtoupper changes only ASCII letters, whatever the locale.
        $upper = self::tables()['upper'];
        return self::mapNonAscii(strtoupper($s), static fn(array $m): string => $upper[Utf8::ord($m[0])] ?? $m[0]);
    }

    /** Full lowercase form of a string, with the final-sigma rule. */
    public static function downcase(string $s): string
    {
        $lower = self::tables()['lower'];
        if (str_contains($s, 'Σ')) {
            $s = preg_replace_callback('/Σ/u', static fn(array $m): string
                => self::isFinalSigma($s, $m[0][1]) ? 'ς' : 'σ', $s, -1, $count, PREG_OFFSET_CAPTURE)
                ?? throw new \RuntimeException(preg_last_error_msg());
        }
        return self::mapNonAscii(strtolower($s), static fn(array $m): string => $lower[Utf8::ord($m[0])] ?? $m[0]);
    }

    /** Replace every character that isn't ASCII, without an array of them all. */
    private static function mapNonAscii(string $s, \Closure $map): string
    {
        return preg_replace_callback('/[^\x00-\x7F]/u', $map, $s) ?? throw new \RuntimeException(preg_last_error_msg());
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
        $length = Utf8::charLength($s[0]);
        $first = self::upcase(substr($s, 0, $length));
        $rest = self::downcase(substr($s, $length));
        return $first . $rest;
    }

    /**
     * Final sigma (§5.5): Σ becomes ς when the code point next to it on the
     * left exists and is Cased, and the one on the right doesn't exist or isn't
     * Cased. "Next to" skips every Case_Ignorable code point, even if Cased.
     * $at is the byte offset of the Σ.
     */
    private static function isFinalSigma(string $s, int $at): bool
    {
        ['cased' => $cased, 'caseIgnorable' => $ignorable] = self::tables();
        for ($i = $at; ; ) {
            if ($i === 0) {
                return false; // nothing on the left
            }
            do {
                $i--;
            } while ((ord($s[$i]) & 0xC0) === 0x80);
            $cp = Utf8::ord(substr($s, $i, 4));
            if (!isset($ignorable[$cp])) {
                if (!isset($cased[$cp])) {
                    return false;
                }
                break;
            }
        }
        for ($i = $at + strlen('Σ'); $i < strlen($s); $i += Utf8::charLength($s[$i])) {
            $cp = Utf8::ord(substr($s, $i, 4));
            if (!isset($ignorable[$cp])) {
                return !isset($cased[$cp]);
            }
        }
        return true; // nothing on the right
    }
}
