<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The date filter (§5.5). Parses proleptic Gregorian ISO-8601 dates in two
 * strict forms and formats the wall-clock fields and numeric offset exactly as
 * written — no time zone conversion, English names only. PHP's DateTime is not
 * used: it accepts more formats and converts time zones.
 */
final class Date
{
    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December'];
    private const MONTHS_ABBR = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun',
        'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    private const WEEKDAYS = ['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
    private const WEEKDAYS_ABBR = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

    /** @throws ZtmlError value-error at $off for invalid input or format */
    public static function format(string $input, string $format, int $off, Source $src): string
    {
        $f = self::parse($input);
        if ($f === null) {
            throw $src->error('value-error', $off, 'invalid ISO-8601 date: ' . $input);
        }
        return self::render($f, $format, $off, $src);
    }

    /**
     * @return ?array{y:int,m:int,d:int,h:int,i:int,s:int,sign:int,oh:int,om:int}
     */
    private static function parse(string $input): ?array
    {
        // \d matches ASCII digits only (no /u), so non-ASCII digits fail.
        // \A and \z anchor absolutely: PCRE's $ would match before a final LF.
        $re = '/\A(\d{4})-(\d{2})-(\d{2})(?:[Tt ](\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(Z|z|[+-]\d{2}:\d{2})?)?\z/';
        if (preg_match($re, $input, $m) !== 1) {
            return null;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $d = (int) $m[3];
        if ($mo < 1 || $mo > 12 || $d < 1 || $d > self::daysInMonth($y, $mo)) {
            return null;
        }
        $h = 0;
        $mi = 0;
        $s = 0;
        $sign = 1;
        $oh = 0;
        $om = 0;
        if (isset($m[4]) && $m[4] !== '') {
            $h = (int) $m[4];
            $mi = (int) $m[5];
            $s = (int) $m[6];
            if ($h > 23 || $mi > 59 || $s > 59) {
                return null;
            }
            $tz = $m[8] ?? '';
            if ($tz !== '' && $tz !== 'Z' && $tz !== 'z') {
                $sign = $tz[0] === '-' ? -1 : 1;
                $oh = (int) substr($tz, 1, 2);
                $om = (int) substr($tz, 4, 2);
                if ($oh > 23 || $om > 59) {
                    return null;
                }
                if ($sign === -1 && $oh === 0 && $om === 0) {
                    $sign = 1; // -00:00 means +00:00
                }
            }
        }
        return ['y' => $y, 'm' => $mo, 'd' => $d, 'h' => $h, 'i' => $mi, 's' => $s,
            'sign' => $sign, 'oh' => $oh, 'om' => $om];
    }

    private static function isLeap(int $y): bool
    {
        return ($y % 4 === 0 && $y % 100 !== 0) || $y % 400 === 0;
    }

    private static function daysInMonth(int $y, int $m): int
    {
        return match ($m) {
            1, 3, 5, 7, 8, 10, 12 => 31,
            4, 6, 9, 11 => 30,
            2 => self::isLeap($y) ? 29 : 28,
        };
    }

    /** Days since 1970-01-01 (proleptic Gregorian), Howard Hinnant's algorithm. */
    private static function daysFromCivil(int $y, int $m, int $d): int
    {
        $y -= $m <= 2 ? 1 : 0;
        $era = (int) floor($y / 400);
        $yoe = $y - $era * 400;
        $doy = intdiv(153 * ($m + ($m > 2 ? -3 : 9)) + 2, 5) + $d - 1;
        $doe = $yoe * 365 + intdiv($yoe, 4) - intdiv($yoe, 100) + $doy;
        return $era * 146097 + $doe - 719468;
    }

    private static function render(array $f, string $format, int $off, Source $src): string
    {
        $y = $f['y'];
        $mo = $f['m'];
        $d = $f['d'];
        $h = $f['h'];
        $weekday = ((self::daysFromCivil($y, $mo, $d) + 4) % 7 + 7) % 7; // 0 = Sunday
        $doy = $d;
        for ($m = 1; $m < $mo; $m++) {
            $doy += self::daysInMonth($y, $m);
        }
        $h12 = $h % 12;
        if ($h12 === 0) {
            $h12 = 12;
        }
        $sign = $f['sign'] >= 0 ? '+' : '-';
        $zShort = $sign . sprintf('%02d%02d', $f['oh'], $f['om']);
        $zColon = $sign . sprintf('%02d:%02d', $f['oh'], $f['om']);

        $out = '';
        $n = strlen($format);
        for ($i = 0; $i < $n; $i++) {
            $c = $format[$i];
            if ($c !== '%') {
                $out .= $c;
                continue;
            }
            $i++;
            if ($i >= $n) {
                throw $src->error('value-error', $off, 'trailing % in date format');
            }
            $d1 = $format[$i];
            if ($d1 === '%') {
                $out .= '%';
                continue;
            }
            if ($d1 === '-') {
                $i++;
                if ($i >= $n) {
                    throw $src->error('value-error', $off, 'trailing %- in date format');
                }
                $d2 = $format[$i];
                $out .= match ($d2) {
                    'm' => (string) $mo,
                    'd' => (string) $d,
                    'H' => (string) $h,
                    'I' => (string) $h12,
                    default => throw $src->error('value-error', $off, 'unknown date directive %-' . $d2),
                };
                continue;
            }
            if ($d1 === ':') {
                $i++;
                if ($i >= $n || $format[$i] !== 'z') {
                    throw $src->error('value-error', $off, 'unknown date directive %:');
                }
                $out .= $zColon;
                continue;
            }
            $out .= match ($d1) {
                'Y' => sprintf('%04d', $y),
                'y' => sprintf('%02d', $y % 100),
                'm' => sprintf('%02d', $mo),
                'B' => self::MONTHS[$mo - 1],
                'b' => self::MONTHS_ABBR[$mo - 1],
                'd' => sprintf('%02d', $d),
                'e' => sprintf('%2d', $d),
                'A' => self::WEEKDAYS[$weekday],
                'a' => self::WEEKDAYS_ABBR[$weekday],
                'w' => (string) $weekday,
                'u' => (string) ($weekday === 0 ? 7 : $weekday),
                'j' => sprintf('%03d', $doy),
                'H' => sprintf('%02d', $h),
                'I' => sprintf('%02d', $h12),
                'M' => sprintf('%02d', $f['i']),
                'S' => sprintf('%02d', $f['s']),
                'p' => $h < 12 ? 'AM' : 'PM',
                'P' => $h < 12 ? 'am' : 'pm',
                'z' => $zShort,
                'F' => sprintf('%04d-%02d-%02d', $y, $mo, $d),
                'T' => sprintf('%02d:%02d:%02d', $h, $f['i'], $f['s']),
                'R' => sprintf('%02d:%02d', $h, $f['i']),
                default => throw $src->error('value-error', $off, 'unknown date directive %' . $d1),
            };
        }
        return $out;
    }
}
