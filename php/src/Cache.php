<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Keeps compiled files in a folder, as PHP code that OPcache holds in memory.
 *
 * The name of a stored file is a hash of the template's text, the $app keys and
 * the engine. A template that changed therefore has another name: nothing stored
 * is ever out of date, not even when OPcache doesn't look for changed files. It
 * is always safe to delete the folder.
 *
 * The folder holds code that is run. Keep it outside the public folder.
 */
final class Cache
{
    private ?string $engine = null;

    public function __construct(private readonly string $folder)
    {
    }

    /** The compiled file for this template text, or null when it isn't stored. */
    public function get(string $text, array $appKeys, array $pluginSig = [], array $filterNames = []): ?array
    {
        $path = $this->path($text, $appKeys, $pluginSig, $filterNames);
        try {
            // The @ is for a file that is deleted between the two calls.
            $file = is_file($path) ? @include $path : null;
        } catch (\ParseError) {
            // PHP can't read arrays nested thousands deep: compile such a template each time.
            $file = null;
        }
        return is_array($file) ? $file : null;
    }

    public function set(string $text, array $appKeys, array $file, array $pluginSig = [], array $filterNames = []): void
    {
        if (!is_dir($this->folder) && !@mkdir($this->folder, 0777, true) && !is_dir($this->folder)) {
            throw new \RuntimeException('can\'t create the ztml cache folder: ' . $this->folder);
        }
        $path = $this->path($text, $appKeys, $pluginSig, $filterNames);
        $code = "<?php\nreturn " . self::export($file) . ";\n";
        // Written under another name first, so that no request reads half a file.
        $temporary = $path . '.' . bin2hex(random_bytes(6));
        if (@file_put_contents($temporary, $code) !== strlen($code) || !@rename($temporary, $path)) {
            @unlink($temporary);
            throw new \RuntimeException('can\'t write to the ztml cache folder: ' . $this->folder);
        }
    }

    private function path(string $text, array $appKeys, array $pluginSig = [], array $filterNames = []): string
    {
        $this->engine ??= self::engine();
        $fn = array_values(array_unique($filterNames));
        sort($fn, SORT_STRING);
        return $this->folder . '/' . hash('xxh128', serialize([$this->engine, $appKeys, $pluginSig, $fn, $text])) . '.php';
    }

    /** Changes with any file of the engine, so an update never reads what an older one stored. */
    private static function engine(): string
    {
        $state = '';
        foreach (scandir(__DIR__) as $name) {
            $state .= $name . ' ' . filesize(__DIR__ . '/' . $name) . ' ' . filemtime(__DIR__ . '/' . $name) . "\n";
        }
        return hash('xxh128', $state);
    }

    /** A value as PHP code. A compiled file holds only arrays, scalars, maps and lists. */
    private static function export(mixed $value): string
    {
        if (is_array($value)) {
            $isList = array_is_list($value);
            $code = '';
            foreach ($value as $key => $item) {
                $code .= ($isList ? '' : var_export($key, true) . '=>') . self::export($item) . ',';
            }
            return '[' . $code . ']';
        }
        if ($value instanceof ZtmlMap) {
            return 'new \Ztml\ZtmlMap(' . self::export($value->entries()) . ')';
        }
        if ($value instanceof ZtmlList) {
            return 'new \Ztml\ZtmlList(' . self::export($value->items) . ')';
        }
        if (is_float($value) && is_finite($value)) {
            // Not var_export: it rounds when serialize_precision is set.
            $code = sprintf('%.*H', -1, $value);
            return strpbrk($code, '.E') === false ? $code . '.0' : $code;
        }
        if (is_object($value) || is_resource($value)) {
            throw new \LogicException('a compiled file can\'t hold ' . get_debug_type($value));
        }
        return var_export($value, true);
    }
}
