<?php

declare(strict_types=1);

namespace Ztml;

/**
 * A compiled template: the AST plus the declared @props. It holds no data and
 * no render state, so it can be rendered many times, including concurrently,
 * with different data (§4.2, PORTING.md).
 */
final class CompiledTemplate
{
    /** @param list<array> $ast */
    public function __construct(
        private readonly Source $src,
        private readonly array $ast,
        private readonly ?array $props,
    ) {
    }

    /** Render with already-bound ztml data. Mode is "strict" (default) or "lax". */
    public function render(ZtmlMap $data, string $mode = 'strict'): string
    {
        if ($mode !== 'strict' && $mode !== 'lax') {
            throw new \InvalidArgumentException('mode must be "strict" or "lax"');
        }
        return (new Renderer($this->src, $mode))->render($this->ast, $data, $this->props);
    }
}
