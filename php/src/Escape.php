<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Escaping (§8). This is security code: it follows the spec literally and is
 * not made "smarter". PHP's htmlspecialchars is not used because it writes
 * &quot; and &#039; instead of the exact bytes §8.1 requires.
 */
final class Escape
{
    /** HTML escaping (§8.1), in text and attribute values alike. */
    public static function html(string $s): string
    {
        return strtr($s, [
            '&' => '&amp;',
            '<' => '&lt;',
            '>' => '&gt;',
            '"' => '&#34;',
            "'" => '&#39;',
        ]);
    }
}
