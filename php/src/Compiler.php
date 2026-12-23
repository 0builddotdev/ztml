<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Compile (§3): scan the template (§6), build the directive tree (§5.2) and
 * parse every expression (§5.4), reporting the compile error with the earliest
 * position — all without any data. The result is a CompiledTemplate that holds
 * no data and can be rendered many times.
 */
final class Compiler
{
    public static function compile(Source $src, array $appKeys = []): CompiledTemplate
    {
        $scanner = new Scanner($src);
        $res = $scanner->scan();

        $builder = new TreeBuilder($src, $res['tokens'], $scanner, $res['props'], $res['aborted'], $res['breakOff'], $appKeys);
        $tree = $builder->build();

        $errors = array_merge($res['errors'], $tree['errors']);
        if ($errors !== []) {
            usort($errors, static function (array $a, array $b): int {
                $c = $a['offset'] <=> $b['offset'];
                if ($c !== 0) {
                    return $c;
                }
                // At one {{ the place/safety check (invalid-interpolation) is
                // decided before the content is parsed or whether it is closed,
                // so it wins over a syntax-error at the same position (§6.3,
                // §8.5; review A2/F2).
                if ($a['code'] === 'invalid-interpolation' && $b['code'] === 'syntax-error') {
                    return -1;
                }
                if ($b['code'] === 'invalid-interpolation' && $a['code'] === 'syntax-error') {
                    return 1;
                }
                // Directive validity (combination and chain placement) is checked
                // before the directive's = and value (§5.2), so an
                // invalid-directive wins over a value syntax-error at the same
                // attribute name (review H5: orphan elsif without a value).
                if ($a['code'] === 'invalid-directive' && $b['code'] === 'syntax-error') {
                    return -1;
                }
                if ($b['code'] === 'invalid-directive' && $a['code'] === 'syntax-error') {
                    return 1;
                }
                return 0;
            });
            $first = $errors[0];
            throw $src->error($first['code'], $first['offset'], $first['message']);
        }

        return new CompiledTemplate($src, $tree['nodes'], $tree['props'], $appKeys);
    }
}