<?php

declare(strict_types=1);

namespace Ztml;

/**
 * A start-tag attribute plugin (§9).
 *
 *   new Ztml\Plugin(
 *       on: ['data-u', 'cls', 'stl'],
 *       with: ['class', 'style'],
 *       run: U::tag(...),
 *       version: U::VERSION,
 *   )
 */
final class Plugin
{
    /** @var list<string> ASCII-lowercase trigger attribute names */
    public readonly array $on;
    /** @var list<string> ASCII-lowercase extra readable/writable attribute names */
    public readonly array $with;
    public readonly \Closure $run;
    public readonly string $version;
    /** @var array<string, true> */
    public readonly array $onSet;
    /** @var array<string, true> union of on and with */
    public readonly array $watchedSet;

    /**
     * @param list<string> $on non-empty list of trigger attribute names
     * @param callable(string, array<string, mixed>): array<string, mixed> $run
     * @param string $version non-empty string identifying plugin behavior in compile caches
     * @param list<string> $with optional extra attribute names the plugin may read/write
     */
    public function __construct(
        array $on,
        callable $run,
        string $version,
        array $with = [],
    ) {
        if ($on === []) {
            throw new \InvalidArgumentException('ztml plugin: on must not be empty');
        }
        if ($version === '') {
            throw new \InvalidArgumentException('ztml plugin: version must not be empty');
        }
        $normOn = [];
        $onSet = [];
        $watchedSet = [];
        foreach ($on as $name) {
            $lower = self::validateName($name);
            if (!isset($onSet[$lower])) {
                $normOn[] = $lower;
                $onSet[$lower] = true;
                $watchedSet[$lower] = true;
            }
        }
        $normWith = [];
        foreach ($with as $name) {
            $lower = self::validateName($name);
            if (!isset($watchedSet[$lower])) {
                $normWith[] = $lower;
                $watchedSet[$lower] = true;
            }
        }
        $this->on = $normOn;
        $this->with = $normWith;
        $this->run = $run instanceof \Closure ? $run : \Closure::fromCallable($run);
        $this->version = $version;
        $this->onSet = $onSet;
        $this->watchedSet = $watchedSet;
    }

    private static function validateName(mixed $name): string
    {
        if (!is_string($name) || $name === '') {
            throw new \InvalidArgumentException('ztml plugin: attribute name must be a non-empty string');
        }
        if (Utf8::validLength($name) < strlen($name)) {
            throw new \InvalidArgumentException('ztml plugin: attribute name is not valid UTF-8: ' . $name);
        }
        if (preg_match('/[\t\n\f\r \/>="\'\<]/', $name) === 1) {
            throw new \InvalidArgumentException('ztml plugin: invalid attribute name: ' . $name);
        }
        $lower = strtolower($name);
        if (str_starts_with($lower, 'data-zt-')) {
            throw new \InvalidArgumentException('ztml plugin: attribute name must not start with data-zt-: ' . $name);
        }
        return $lower;
    }
}
