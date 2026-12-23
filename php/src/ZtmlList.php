<?php

declare(strict_types=1);

namespace Ztml;

/** An ordered sequence of ztml values (§4.1). */
final class ZtmlList
{
    /** @param list<mixed> $items */
    public function __construct(public readonly array $items = [])
    {
    }

    public function count(): int
    {
        return count($this->items);
    }
}
