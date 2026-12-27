<?php

declare(strict_types=1);

namespace Ztml;

/**
 * ztml for PHP — public API. Ztml\Views is the short way to render a folder of
 * templates; these are the steps under it.
 *
 *   $t = Ztml::compile($templateString);          // compile errors here, no data
 *   echo Ztml::render($t, $hostData);             // strict by default
 *   echo Ztml::render($t, $hostData, 'lax');
 *   $t = Ztml::compileFile('pages/home', $loader); // entry with a path (§5.6)
 *
 * Template errors are Ztml\ZtmlError with ->errorCode, ->errorLine,
 * ->errorColumn. Invalid host data or JSON throws Ztml\ZtmlDataError (a
 * separate class, not a template error). Data may be any host value (see
 * Ztml\Host) or a JSON string decoded with Ztml\Json::decode.
 */
final class Ztml
{
    /** The one spec version this engine implements (§2). */
    public const SPEC_VERSION = '0.5.0-draft';

    /** For a draft, the suite commit it implements (PORTING.md "Saying what you
     *  support"): drafts change without a new number, so name the commit. */
    public const SPEC_COMMIT = 'bb973ab';

    /** Compile a template string. Throws ZtmlError on any compile error (§3).
     *  $appKeys are the registered keys of $app (§4.7), known before compile.
     *  $loader maps a file path used by data-zt-render/@layout to its template
     *  text, or null when the file does not exist (§5.6); it must return a
     *  string or null, nothing else. The entry is a pathless string: no target
     *  means it, so "template" goes to the loader like any other path (review
     *  M3). Use compileFile to give the entry a path. Without a loader, no
     *  other file can be read, so any file target is an unknown-block. */
    public static function compile(string $template, array $appKeys = [], ?callable $loader = null, array $plugins = [], array $filters = []): CompiledTemplate
    {
        return Compiler::compile(new Source($template), $appKeys, $loader, null, null, $plugins, $filters);
    }

    /** Compile the file at $path, taken from the loader, as the entry (§5.6,
     *  review M3). The entry has that path: a target naming it renders the
     *  entry, and errors in it carry it. $path must be a valid file path (the
     *  §5.6 name rules, no #block). The loader must return a string or null;
     *  null for the entry throws RuntimeException (the entry must exist), any
     *  other non-string throws TypeError. $appKeys are the registered keys of
     *  $app (§4.7). With $cache, a file that didn't change isn't compiled again.
     *  $plugins are start-tag attribute plugins (§9).
     *  Throws ZtmlError on any compile error (§3). */
    public static function compileFile(string $path, callable $loader, array $appKeys = [], ?Cache $cache = null, array $plugins = [], array $filters = []): CompiledTemplate
    {
        if (!Blocks::validFilePath($path)) {
            throw new \InvalidArgumentException('the entry path must be a valid file path (§5.6), got: ' . $path);
        }
        $text = Compiler::load($loader, $path);
        if ($text === null) {
            throw new \RuntimeException('the entry file does not exist: ' . $path);
        }
        return Compiler::compile(new Source($text, $path), $appKeys, $loader, $path, $cache, $plugins, $filters);
    }

    /**
     * Render a compiled template with host data (§4.2) in strict or lax mode.
     * Throws ZtmlError on a render error and ZtmlDataError on invalid data. The
     * template is not modified. An empty array at the top level is an empty
     * map (so render($t) and render($t, []) work); nested [] still bind to lists.
     * $app holds the values of the registered $app keys for this render (§4.7).
     * When $block is given, render only that fragment/snippet of the entry with
     * the data as its inputs (§5.6).
     */
    public static function render(CompiledTemplate $template, mixed $data = [], string $mode = 'strict', mixed $app = [], ?string $block = null, array $filters = []): string
    {
        [$bound, $appBound] = self::bindInputs($data, $app);
        return $template->render($bound, $mode, $appBound, $block, $filters);
    }

    /**
     * Render and return a RenderResult: the output plus the stacks that were
     * pushed but never rendered (§5.7). Use this when a template may push to a
     * stack that is not in the output (a host block render, or a misspelled
     * name); render() throws rather than drop those stacks silently.
     */
    public static function renderResult(CompiledTemplate $template, mixed $data = [], string $mode = 'strict', mixed $app = [], ?string $block = null, array $filters = []): RenderResult
    {
        [$bound, $appBound] = self::bindInputs($data, $app);
        return $template->renderResult($bound, $mode, $appBound, $block, $filters);
    }

    /** Bind the render data and $app values to ztml maps (§4.2, §4.7). */
    private static function bindInputs(mixed $data, mixed $app): array
    {
        if (is_array($data) && $data === []) {
            $data = new ZtmlMap();
        }
        $bound = Host::bind($data);
        if (!$bound instanceof ZtmlMap) {
            throw new ZtmlDataError('render data must bind to a map');
        }
        $appBound = new ZtmlMap();
        if (!($app === [] || $app === null)) {
            $b = Host::bind($app);
            if (!$b instanceof ZtmlMap) {
                throw new ZtmlDataError('$app values must bind to a map');
            }
            $appBound = $b;
        }
        return [$bound, $appBound];
    }

    /** Decode a JSON data string with the ztml decoder (§4.1). */
    public static function decodeJson(string $json): mixed
    {
        return Json::decode($json);
    }
}
