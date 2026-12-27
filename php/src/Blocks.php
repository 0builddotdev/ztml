<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Block directive grammars (§5.6): data-zt-fragment, data-zt-snippet and
 * data-zt-render. The target (a block_name, or for render also a string path)
 * is read here; the argument list is parsed by Expr::parseBlockArgs (§5.4).
 * Paths are validated against the §5.6 name rules before any file is touched,
 * so a target can never reach outside the template folder.
 *
 *   block_name = ( "A".."Z" | "a".."z" | "_" ) { "A".."Z" | "a".."z" | "0".."9" | "_" | "-" } ;
 *   fragment   = block_name { "," argument } ;
 *   snippet    = block_name { "," declaration } ;
 *   render     = ( block_name | string ) { "," argument } ;
 *   argument   = identifier [ ":" no_pipe_expr ] ;
 */
final class Blocks
{
    /**
     * Parse a fragment value: block_name then arguments. Each argument's value
     * is the in-place value (not a default), compiled in the outer scope; a
     * shorthand name stands for the same-named outer variable.
     *
     * @return array{name: ?string, nameOff: int, inputs: list<array>, errors: list<array>}
     */
    public static function parseFragment(array $chars, array $offs, int $valueEnd, array $decls, int $decodeErr, array $appKeys, array $hostFilters = []): array
    {
        [$name, $nameOff, $i, $err] = self::readBlockName($chars, $offs, $valueEnd);
        $errors = $err !== null ? [$err] : [];
        $inputs = [];
        if ($err === null) {
            $expr = new Expr(array_slice($chars, $i), array_slice($offs, $i), $valueEnd, $decls, $decodeErr, $appKeys, $hostFilters);
            $r = $expr->parseBlockArgs(false);
            $inputs = $r['inputs'];
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
        }
        return ['name' => $name, 'nameOff' => $nameOff, 'inputs' => $inputs, 'errors' => $errors];
    }

    /**
     * Parse a snippet value: block_name then declarations (§5.3). A default
     * sees only the snippet inputs before it and $app (not the outer scope).
     *
     * @return array{name: ?string, nameOff: int, inputs: list<array>, errors: list<array>}
     */
    public static function parseSnippet(array $chars, array $offs, int $valueEnd, array $decls, int $decodeErr, array $appKeys, array $hostFilters = []): array
    {
        [$name, $nameOff, $i, $err] = self::readBlockName($chars, $offs, $valueEnd);
        $errors = $err !== null ? [$err] : [];
        $inputs = [];
        if ($err === null) {
            $expr = new Expr(array_slice($chars, $i), array_slice($offs, $i), $valueEnd, $decls, $decodeErr, $appKeys, $hostFilters);
            $r = $expr->parseBlockArgs(true);
            $inputs = $r['inputs'];
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
        }
        return ['name' => $name, 'nameOff' => $nameOff, 'inputs' => $inputs, 'errors' => $errors];
    }

    /**
     * Parse a render value: a target (block_name for a local block, or a string
     * path, optionally path#block) then arguments. A string path is validated
     * (§5.6); an invalid one is a syntax-error at its opening quote. target is
     * ['kind' => 'local'|'file', 'name' => ?blockName, 'path' => ?string, 'block' => ?string].
     *
     * @return array{target: ?array, targetOff: int, inputs: list<array>, errors: list<array>}
     */
    public static function parseRender(array $chars, array $offs, int $valueEnd, array $decls, int $decodeErr, array $appKeys, array $hostFilters = []): array
    {
        $n = count($chars);
        $i = self::skipWs($chars, 0);
        $errors = [];
        $target = null;
        $targetOff = $i < $n ? $offs[$i] : $valueEnd;
        if ($i < $n && ($chars[$i] === '"' || $chars[$i] === "'")) {
            [$str, $next, $strErr] = self::readString($chars, $offs, $i);
            if ($strErr !== null) {
                $errors[] = $strErr;
            } else {
                [$path, $block, $pathErr] = self::splitPath($str, $targetOff);
                if ($pathErr !== null) {
                    $errors[] = $pathErr;
                } else {
                    $target = ['kind' => 'file', 'name' => null, 'path' => $path, 'block' => $block];
                }
            }
            $i = $next;
        } else {
            [$name, $nameOff, $next, $err] = self::readBlockName($chars, $offs, $valueEnd);
            $targetOff = $nameOff;
            if ($err !== null) {
                $errors[] = $err;
            } else {
                $target = ['kind' => 'local', 'name' => $name, 'path' => null, 'block' => null];
            }
            $i = $next;
        }
        $inputs = [];
        if ($errors === []) {
            $expr = new Expr(array_slice($chars, $i), array_slice($offs, $i), $valueEnd, $decls, $decodeErr, $appKeys, $hostFilters);
            $r = $expr->parseBlockArgs(false);
            $inputs = $r['inputs'];
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
        }
        return ['target' => $target, 'targetOff' => $targetOff, 'inputs' => $inputs, 'errors' => $errors];
    }

    /**
     * Parse a data-zt-slot value (§5.6): block_name then arguments (the values the
     * slot passes), compiled in the scope where the slot is written. Same shape
     * as a fragment.
     *
     * @return array{name: ?string, nameOff: int, inputs: list<array>, errors: list<array>}
     */
    public static function parseSlot(array $chars, array $offs, int $valueEnd, array $decls, int $decodeErr, array $appKeys, array $hostFilters = []): array
    {
        [$name, $nameOff, $i, $err] = self::readBlockName($chars, $offs, $valueEnd);
        $errors = $err !== null ? [$err] : [];
        $inputs = [];
        if ($err === null) {
            $expr = new Expr(array_slice($chars, $i), array_slice($offs, $i), $valueEnd, $decls, $decodeErr, $appKeys, $hostFilters);
            $r = $expr->parseBlockArgs(false);
            $inputs = $r['inputs'];
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
        }
        return ['name' => $name, 'nameOff' => $nameOff, 'inputs' => $inputs, 'errors' => $errors];
    }

    /**
     * Parse a data-zt-fill value (§5.6): block_name then identifiers (the inputs
     * the fill uses from the slot). No values are allowed.
     *
     * @return array{name: ?string, nameOff: int, inputs: list<array>, errors: list<array>}
     */
    public static function parseFill(array $chars, array $offs, int $valueEnd, array $decls, int $decodeErr, array $appKeys, array $hostFilters = []): array
    {
        [$name, $nameOff, $i, $err] = self::readBlockName($chars, $offs, $valueEnd);
        $errors = $err !== null ? [$err] : [];
        $inputs = [];
        if ($err === null) {
            $expr = new Expr(array_slice($chars, $i), array_slice($offs, $i), $valueEnd, $decls, $decodeErr, $appKeys, $hostFilters);
            $r = $expr->parseFillIdents();
            $inputs = $r['inputs'];
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
        }
        return ['name' => $name, 'nameOff' => $nameOff, 'inputs' => $inputs, 'errors' => $errors];
    }

    /**
     * Parse a single block_name value (§5.7 once/push/stack keys): one name,
     * nothing else. The name is case-sensitive and shared by all files;
     * surrounding whitespace is skipped. A missing/invalid name or anything
     * after it is a syntax-error.
     *
     * @return array{name: ?string, nameOff: int, errors: list<array>}
     */
    public static function parseKeyName(array $chars, array $offs, int $valueEnd): array
    {
        [$name, $nameOff, $i, $err] = self::readBlockName($chars, $offs, $valueEnd);
        $errors = $err !== null ? [$err] : [];
        if ($err === null) {
            $i = self::skipWs($chars, $i);
            if ($i < count($chars)) {
                $errors[] = self::err('syntax-error', $offs[$i], 'a once key is a single block name');
            }
        }
        return ['name' => $name, 'nameOff' => $nameOff, 'errors' => $errors];
    }

    /**
     * Parse an @layout value (§5.3): a string target (path, optionally path#block)
     * then arguments. A name without quotes is a syntax-error. The arguments see
     * the names declared before the @layout.
     *
     * @return array{target: ?array, targetOff: int, inputs: list<array>, errors: list<array>}
     */
    public static function parseLayout(array $chars, array $offs, int $valueEnd, array $decls, int $decodeErr, array $appKeys, array $hostFilters = []): array
    {
        $n = count($chars);
        $i = self::skipWs($chars, 0);
        $errors = [];
        $target = null;
        $targetOff = $i < $n ? $offs[$i] : $valueEnd;
        if ($i >= $n || ($chars[$i] !== '"' && $chars[$i] !== "'")) {
            $errors[] = self::err('syntax-error', $targetOff, 'expected a quoted layout path');
        } else {
            [$str, $next, $strErr] = self::readString($chars, $offs, $i);
            if ($strErr !== null) {
                $errors[] = $strErr;
            } else {
                [$path, $block, $pathErr] = self::splitPath($str, $targetOff);
                if ($pathErr !== null) {
                    $errors[] = $pathErr;
                } else {
                    $target = ['kind' => 'file', 'name' => null, 'path' => $path, 'block' => $block];
                }
            }
            $i = $next;
        }
        $inputs = [];
        if ($errors === []) {
            $expr = new Expr(array_slice($chars, $i), array_slice($offs, $i), $valueEnd, $decls, $decodeErr, $appKeys, $hostFilters);
            $r = $expr->parseBlockArgs(false);
            $inputs = $r['inputs'];
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
        }
        return ['target' => $target, 'targetOff' => $targetOff, 'inputs' => $inputs, 'errors' => $errors];
    }

    /**
     * Read a block_name (§5.6) at the first non-whitespace code point. Returns
     * [name, nameOff, nextIndex, error]. A missing or invalid name is a
     * syntax-error at its first character (or the value end when empty).
     *
     * @return array{0: ?string, 1: int, 2: int, 3: ?array}
     */
    private static function readBlockName(array $chars, array $offs, int $valueEnd): array
    {
        $n = count($chars);
        $i = self::skipWs($chars, 0);
        if ($i >= $n) {
            return [null, $valueEnd, $i, self::err('syntax-error', $valueEnd, 'expected a block name')];
        }
        $c = $chars[$i];
        if (!self::nameStart($c)) {
            return [null, $offs[$i], $i, self::err('syntax-error', $offs[$i], 'invalid block name')];
        }
        $start = $i;
        $off = $offs[$i];
        $i++;
        while ($i < $n && self::nameChar($chars[$i])) {
            $i++;
        }
        $name = implode('', array_slice($chars, $start, $i - $start));
        return [$name, $off, $i, null];
    }

    /**
     * Read a §5.4 string literal (the render path). Returns [value, nextIndex,
     * error]; an unclosed or invalid string is a syntax-error at its opening
     * quote.
     *
     * @return array{0: string, 1: int, 2: ?array}
     */
    private static function readString(array $chars, array $offs, int $start): array
    {
        $n = count($chars);
        $quote = $chars[$start];
        $off = $offs[$start];
        $i = $start + 1;
        $value = '';
        while ($i < $n) {
            $c = $chars[$i];
            if ($c === $quote) {
                return [$value, $i + 1, null];
            }
            if ($c === "\r" || $c === "\n") {
                return ['', $i, self::err('syntax-error', $off, 'unclosed string (line break)')];
            }
            if ($c === '\\') {
                $i++;
                if ($i >= $n) {
                    return ['', $i, self::err('syntax-error', $off, 'unclosed string')];
                }
                $mapped = match ($chars[$i]) {
                    '\\' => '\\', '"' => '"', "'" => "'", 'n' => "\n", 'r' => "\r", 't' => "\t",
                    default => null,
                };
                if ($mapped === null) {
                    return ['', $i, self::err('syntax-error', $off, 'invalid string escape')];
                }
                $value .= $mapped;
                $i++;
                continue;
            }
            $value .= $c;
            $i++;
        }
        return ['', $i, self::err('syntax-error', $off, 'unclosed string')];
    }

    /**
     * Split a render path into its file path and optional #block, validating
     * both (§5.6). A path is one or more names separated by '/'; a name is
     * [A-Za-z0-9_.-]+ and does not start with '.'. The block is a block_name.
     * Any violation is a syntax-error at the target's opening quote.
     *
     * @return array{0: ?string, 1: ?string, 2: ?array}
     */
    private static function splitPath(string $s, int $off): array
    {
        $block = null;
        $hash = strpos($s, '#');
        if ($hash !== false) {
            $block = substr($s, $hash + 1);
            $s = substr($s, 0, $hash);
            if ($block === '' || !self::validBlockName($block)) {
                return [null, null, self::err('syntax-error', $off, 'invalid block name in path')];
            }
        }
        if ($s === '') {
            return [null, null, self::err('syntax-error', $off, 'empty file path')];
        }
        if (!self::validFilePath($s)) {
            return [null, null, self::err('syntax-error', $off, 'invalid file path')];
        }
        return [$s, $block, null];
    }

    /**
     * Whether a string is a whole §5.6 file path: one or more names separated
     * by '/', each [A-Za-z0-9_.-]+ not starting with '.' (no #block). Also
     * validates the entry path of Ztml::compileFile, which lives in the same
     * path namespace as render targets (review M3).
     */
    public static function validFilePath(string $s): bool
    {
        if ($s === '') {
            return false;
        }
        foreach (explode('/', $s) as $name) {
            // \z anchors absolutely: PCRE's $ also matches before a final LF,
            // which would accept a path ending in a line break (review M1).
            if ($name === '' || $name[0] === '.' || preg_match('/^[A-Za-z0-9_.-]+\z/', $name) !== 1) {
                return false;
            }
        }
        return true;
    }

    /** Whether a string is a whole block_name (§5.6). \z, not $: PCRE's $ also
     *  matches before a final LF (review M1). */
    public static function validBlockName(string $s): bool
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_-]*\z/', $s) === 1;
    }

    private static function nameStart(string $c): bool
    {
        return ($c >= 'A' && $c <= 'Z') || ($c >= 'a' && $c <= 'z') || $c === '_';
    }

    private static function nameChar(string $c): bool
    {
        return self::nameStart($c) || ($c >= '0' && $c <= '9') || $c === '-';
    }

    private static function skipWs(array $chars, int $i): int
    {
        $n = count($chars);
        while ($i < $n && ($chars[$i] === ' ' || $chars[$i] === "\t" || $chars[$i] === "\r" || $chars[$i] === "\n")) {
            $i++;
        }
        return $i;
    }

    private static function err(string $code, int $off, string $msg): array
    {
        return ['code' => $code, 'offset' => $off, 'message' => $msg];
    }
}

