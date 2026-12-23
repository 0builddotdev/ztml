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
    public static function compile(Source $src): CompiledTemplate
    {
        $scanner = new Scanner($src);
        $res = $scanner->scan();

        $builder = new TreeBuilder($src, $res['tokens'], $scanner, $res['props'], $res['aborted']);
        $tree = $builder->build();

        $errors = array_merge($res['errors'], $tree['errors']);
        if ($errors !== []) {
            usort($errors, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
            $first = $errors[0];
            throw $src->error($first['code'], $first['offset'], $first['message']);
        }

        return new CompiledTemplate($src, $tree['nodes'], $res['props']);
    }
}