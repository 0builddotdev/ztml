<?php

declare(strict_types=1);

/**
 * ztml for PHP — public API.
 *
 *   require 'php/ztml.php';
 *   $t = Ztml\Ztml::compile($templateString);          // compile errors here, no data
 *   echo Ztml\Ztml::render($t, $hostData);             // strict by default
 *   echo Ztml\Ztml::render($t, $hostData, 'lax');
 *
 * Errors are Ztml\ZtmlError with ->errorCode, ->line, ->column. Data may be any
 * host value (see Ztml\Host) or a JSON string decoded with Ztml\Json::decode.
 * Implements ztml spec 0.1.0 (Ztml\Ztml::SPEC_VERSION). No Composer packages;
 * see php/README.md for the PHP extensions used.
 */

namespace Ztml;

spl_autoload_register(static function (string $class): void {
    if (!str_starts_with($class, 'Ztml\\')) {
        return;
    }
    $name = substr($class, 5);
    $file = __DIR__ . '/src/' . $name . '.php';
    if (is_file($file)) {
        require $file;
    }
});

final class Ztml
{
    /** The one spec version this engine implements (§2). */
    public const SPEC_VERSION = '0.1.0';

    /** Compile a template string. Throws ZtmlError on any compile error (§3). */
    public static function compile(string $template): CompiledTemplate
    {
        return Compiler::compile(new Source($template));
    }

    /**
     * Render a compiled template with host data (§4.2) in strict or lax mode.
     * Throws ZtmlError on a render error. The template is not modified.
     */
    public static function render(CompiledTemplate $template, mixed $data = [], string $mode = 'strict'): string
    {
        $bound = Host::bind($data);
        if (!$bound instanceof ZtmlMap) {
            throw new ZtmlError('type-error', 1, 1, 'render data must bind to a map');
        }
        return $template->render($bound, $mode);
    }

    /** Decode a JSON data string with the ztml decoder (§4.1). */
    public static function decodeJson(string $json): mixed
    {
        return Json::decode($json);
    }
}
