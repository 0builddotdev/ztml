<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Renders the templates in a folder. The path 'pages/home' is the file
 * pages/home.html, also in data-zt-render and @layout.
 *
 *   $views = new Ztml\Views('/app/views', '/app/writable/ztml', ['user' => $user]);
 *   echo $views->render('pages/home', ['posts' => $posts]);
 *   echo $views->render('pages/home', ['post' => $post], block: 'post-row');
 */
final class Views
{
    private readonly ?Cache $cache;

    /**
     * @param ?string $cacheFolder where compiled templates are kept (see Cache);
     *        null compiles them again for every render
     * @param array<string, mixed> $app the values of $app (§4.7), for every template
     * @param string $mode "strict" or "lax"
     * @param list<Plugin> $plugins start-tag attribute plugins (§9)
     * @param array<string, callable> $filters host filter callables keyed by "url", "asset" or "t" (§10)
     */
    public function __construct(
        private readonly string $folder,
        ?string $cacheFolder = null,
        private readonly array $app = [],
        private readonly string $mode = 'strict',
        private readonly array $plugins = [],
        private readonly array $filters = [],
    ) {
        if (!is_dir($folder)) {
            throw new \InvalidArgumentException('the ztml views folder does not exist: ' . $folder);
        }
        Filters::validateViewsFilters($filters);
        $this->cache = $cacheFolder === null ? null : new Cache($cacheFolder);
    }

    /** Render a template, or only one fragment or snippet of it (§5.6). */
    public function render(string $path, mixed $data = [], ?string $block = null): string
    {
        return Ztml::render($this->compile($path), $data, $this->mode, $this->app, $block, $this->filters);
    }

    /** Like render(), and also returns the stacks that weren't output (§5.7). */
    public function renderResult(string $path, mixed $data = [], ?string $block = null): RenderResult
    {
        return Ztml::renderResult($this->compile($path), $data, $this->mode, $this->app, $block, $this->filters);
    }

    private function compile(string $path): CompiledTemplate
    {
        return Ztml::compileFile($path, $this->load(...), array_keys($this->app), $this->cache, $this->plugins, array_keys($this->filters));
    }

    /** The engine only asks for valid paths (§5.6), which can't leave the folder. */
    private function load(string $path): ?string
    {
        $file = $this->folder . '/' . $path . '.html';
        if (!is_file($file)) {
            return null;
        }
        $text = file_get_contents($file);
        if ($text === false) {
            throw new \RuntimeException('can\'t read the template ' . $file);
        }
        return $text;
    }
}
