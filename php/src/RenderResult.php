<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The result of a render (§5.7): the output bytes, and the stacks that were
 * pushed but never rendered by a data-zt-stack ("left over"), by name in the
 * order they first got non-empty content. An engine must not drop them silently.
 * When nothing is left over, $stacks is an empty map and the output is all there
 * is. If the render raised an error there is no result (no output, no stacks).
 */
final class RenderResult
{
    public function __construct(
        public readonly string $output,
        public readonly ZtmlMap $stacks,
    ) {
    }
}
