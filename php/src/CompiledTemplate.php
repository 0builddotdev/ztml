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
    /**
     * @param list<array> $ast
     * @param ?array $props the parsed @props declarations (names + defaults), or null
     * @param list<string> $appKeys the registered keys of $app (§4.7)
     */
    public function __construct(
        private readonly Source $src,
        private readonly array $ast,
        private readonly ?array $props,
        private readonly array $appKeys = [],
    ) {
    }

    /**
     * Render with already-bound ztml data. Mode is "strict" (default) or "lax".
     * $app holds the values of the registered $app keys for this render only; a
     * registered key without a value is nil (§4.7). No data is kept afterwards.
     */
    public function render(ZtmlMap $data, string $mode = 'strict', ?ZtmlMap $app = null): string
    {
        if ($mode !== 'strict' && $mode !== 'lax') {
            throw new \InvalidArgumentException('mode must be "strict" or "lax"');
        }
        $appMap = new ZtmlMap();
        if ($app !== null) {
            foreach ($this->appKeys as $key) {
                if ($app->has($key)) {
                    $appMap->set($key, $app->get($key));
                }
            }
        }
        return (new Renderer($this->src, $mode, $appMap))->render($this->ast, $data, $this->props);
    }
}
