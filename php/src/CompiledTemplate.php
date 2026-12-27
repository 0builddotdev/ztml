<?php

declare(strict_types=1);

namespace Ztml;

/**
 * A compiled template: the entry file plus every file it renders (§5.6), each
 * with its AST, @props and blocks. It holds no data and no render state, so it
 * can be rendered many times, including concurrently, with different data
 * (§4.2, PORTING.md).
 */
final class CompiledTemplate
{
    /**
     * @param array<string, ?array> $files path => file data (null for a missing file)
     * @param list<string> $order the breadth-first file order (§5.6)
     * @param list<string> $appKeys the registered keys of $app (§4.7)
     * @param string $entryKey the entry's key in $files: its path for
     *        Ztml::compileFile, '' for a pathless string (review M3)
     */
    public function __construct(
        private readonly array $files,
        private readonly array $order,
        private readonly array $appKeys = [],
        private readonly string $entryKey = '',
        private readonly array $plugins = [],
        private readonly array $hostFilters = [],
    ) {
    }

    /**
     * Render with already-bound ztml data. Mode is "strict" (default) or "lax".
     * $app holds the values of the registered $app keys for this render only; a
     * registered key without a value is nil (§4.7). No data is kept afterwards.
     * When $block is given, render only that fragment/snippet of the entry with
     * the data as its inputs (§5.6 "Rendering a block from the host").
     */
    public function render(ZtmlMap $data, string $mode = 'strict', ?ZtmlMap $app = null, ?string $block = null, array $filters = []): string
    {
        $result = $this->renderResult($data, $mode, $app, $block, $filters);
        if ($result->stacks->count() > 0) {
            // Never drop left-over stacks silently (§5.7): the simple string API
            // cannot carry them, so point the host at renderResult().
            throw new \LogicException('data-zt-push left stacks that no data-zt-stack rendered; use renderResult() to get them (§5.7)');
        }
        return $result->output;
    }

    /**
     * Render and return the output together with the stacks that were pushed but
     * never rendered (§5.7 "Stacks that aren't in the output"). When nothing is
     * left over the result's stacks are empty. A render error throws (no result).
     */
    public function renderResult(ZtmlMap $data, string $mode = 'strict', ?ZtmlMap $app = null, ?string $block = null, array $filters = []): RenderResult
    {
        if ($mode !== 'strict' && $mode !== 'lax') {
            throw new \InvalidArgumentException('mode must be "strict" or "lax"');
        }
        $hostFilterFns = Filters::resolveHostCallables($this->hostFilters, $filters);
        $appMap = new ZtmlMap();
        if ($app !== null) {
            foreach ($this->appKeys as $key) {
                if ($app->has($key)) {
                    $appMap->set($key, $app->get($key));
                }
            }
        }
        $renderer = new Renderer($this->files, $this->entryKey, $mode, $appMap, $this->plugins, $hostFilterFns);
        if ($block !== null) {
            $output = $renderer->renderHostBlock($this->entryKey, $block, $data);
        } else {
            $output = $renderer->renderFile($this->files[$this->entryKey], $data);
        }
        [$output, $stacks] = $renderer->finalizeStacks($output);
        return new RenderResult($output, $stacks);
    }
}
