<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Compile (§3): scan the template, parse every expression, and report the
 * compile error with the earliest position — all without any data. The result
 * is a CompiledTemplate that holds no data and can be rendered many times.
 */
final class Compiler
{
    public static function compile(Source $src): CompiledTemplate
    {
        $scanner = new Scanner($src);
        $res = $scanner->scan();
        $tokens = $res['tokens'];
        $errors = $res['errors'];
        $props = $res['props'];

        // Parse every interpolation (§5.4), attaching its AST and start offset.
        foreach ($tokens as &$token) {
            if ($token['kind'] === 'text') {
                foreach ($token['parts'] as &$part) {
                    if ($part['kind'] === 'interp') {
                        self::parseInterp($part, $props, $errors);
                    }
                }
                unset($part);
            } elseif ($token['kind'] === 'start') {
                foreach ($token['interps'] as &$interp) {
                    self::parseInterp($interp, $props, $errors);
                }
                unset($interp);
            }
        }
        unset($token);

        if ($errors !== []) {
            usort($errors, static fn(array $a, array $b): int => $a['offset'] <=> $b['offset']);
            $first = $errors[0];
            throw $src->error($first['code'], $first['offset'], $first['message']);
        }

        // Statement comments are removed with their unit (§5.2, §5.3).
        $removed = [];
        foreach ($tokens as $token) {
            if ($token['kind'] === 'comment' && $token['statement']) {
                $removed[] = [$token['unitStart'], $token['unitEnd']];
            }
        }
        usort($removed, static fn(array $a, array $b): int => $a[0] <=> $b[0]);

        $ast = [];
        foreach ($tokens as $token) {
            switch ($token['kind']) {
                case 'text':
                    foreach ($token['parts'] as $part) {
                        if ($part['kind'] === 'raw') {
                            self::addRaw($ast, $part['start'], $part['end'], $removed);
                        } else {
                            $ast[] = self::interpNode($part);
                        }
                    }
                    break;
                case 'comment':
                    if (!$token['statement']) {
                        self::addRaw($ast, $token['start'], $token['end'], $removed);
                    }
                    break;
                case 'decl':
                case 'end':
                    self::addRaw($ast, $token['start'], $token['end'], $removed);
                    break;
                case 'start':
                    $cursor = $token['start'];
                    foreach ($token['interps'] as $interp) {
                        if ($interp['start'] > $cursor) {
                            self::addRaw($ast, $cursor, $interp['start'], $removed);
                        }
                        $ast[] = self::interpNode($interp);
                        $cursor = $interp['end'];
                    }
                    if ($cursor < $token['end']) {
                        self::addRaw($ast, $cursor, $token['end'], $removed);
                    }
                    break;
            }
        }
        return new CompiledTemplate($src, $ast, $props);
    }

    private static function parseInterp(array &$interp, ?array $props, array &$errors): void
    {
        $expr = new Expr($interp['chars'], $interp['offsets'], $interp['exprEnd'], $props);
        $r = $expr->parse();
        $interp['node'] = $r['node'];
        $interp['off'] = $r['startOff'];
        foreach ($r['errors'] as $e) {
            $errors[] = $e;
        }
    }

    private static function interpNode(array $interp): array
    {
        return [
            'kind' => 'interp', 'node' => $interp['node'], 'off' => $interp['off'],
            'attrName' => $interp['attrName'],
        ];
    }

    /** Add raw bytes, subtracting any removed unit ranges. */
    private static function addRaw(array &$ast, int $a, int $b, array $removed): void
    {
        $cur = $a;
        foreach ($removed as [$rs, $re]) {
            if ($re <= $cur) {
                continue;
            }
            if ($rs >= $b) {
                break;
            }
            if ($rs > $cur) {
                $ast[] = ['kind' => 'raw', 'start' => $cur, 'end' => $rs];
            }
            $cur = max($cur, $re);
            if ($cur >= $b) {
                break;
            }
        }
        if ($cur < $b) {
            $ast[] = ['kind' => 'raw', 'start' => $cur, 'end' => $b];
        }
    }
}
