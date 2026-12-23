<?php

declare(strict_types=1);

namespace Ztml;

/**
 * A string-keyed map in insertion order (§4.1). Setting an existing key keeps
 * its first position and takes the last value. PHP arrays cast integer-like
 * string keys to int, so keys are stored behind a NUL prefix that keeps them
 * strings; the original key is kept alongside each value.
 */
final class ZtmlMap
{
    /** @var array<string, array{0: string, 1: mixed}> */
    private array $entries = [];

    /** @param iterable<array{0: string, 1: mixed}> $entries */
    public function __construct(iterable $entries = [])
    {
        foreach ($entries as [$key, $value]) {
            $this->set($key, $value);
        }
    }

    public function set(string $key, mixed $value): void
    {
        $this->entries["\0" . $key] = [$key, $value];
    }

    public function has(string $key): bool
    {
        return isset($this->entries["\0" . $key]) || array_key_exists("\0" . $key, $this->entries);
    }

    public function get(string $key): mixed
    {
        return $this->entries["\0" . $key][1] ?? null;
    }

    public function remove(string $key): void
    {
        unset($this->entries["\0" . $key]);
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** @return list<array{0: string, 1: mixed}> */
    public function entries(): array
    {
        return array_values($this->entries);
    }
}
