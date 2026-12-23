<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Directive attributes (§5.2): parse and validate the data-zt-* attributes of
 * one start tag at compile time, without any data. Directive values are
 * expressions: character references are decoded once (§6.4) and `{{` outside a
 * string literal is an invalid-interpolation. The for clause (§5.2 Loops) is
 * parsed here too. Errors are collected with original-template offsets so §3
 * can report the earliest.
 */
final class Directives
{
    private const CONTROL = ['if', 'elsif', 'else', 'unless', 'for'];

    /**
     * Parse the directives on a start tag. $attrs is the scanner's attribute
     * list; $lname the lower-case element name; $selfCloseEffective whether the
     * tag self-closes in its svg/math context; $decls the enclosing declaration
     * groups. Returns ['dirs' => list, 'errors' => list].
     *
     * @return array{dirs: list<array>, errors: list<array>}
     */
    public static function parse(array $attrs, string $lname, bool $selfCloseEffective, array $decls, Source $src, array $appKeys = []): array
    {
        $errors = [];
        $raw = [];
        foreach ($attrs as $attr) {
            $lower = strtolower($attr['name']);
            if (!str_starts_with($lower, 'data-zt-')) {
                continue;
            }
            if (str_starts_with($lower, 'data-zt-bind:')) {
                $raw[] = ['kind' => 'bind', 'attr' => $attr, 'target' => substr($attr['name'], strlen('data-zt-bind:'))];
                continue;
            }
            $kind = substr($lower, strlen('data-zt-'));
            if (!in_array($kind, ['if', 'elsif', 'else', 'unless', 'for', 'class', 'html'], true)) {
                continue; // unknown-directive already reported by the scanner (§6.2)
            }
            $raw[] = ['kind' => $kind, 'attr' => $attr, 'target' => null];
        }
        if ($raw === []) {
            return ['dirs' => [], 'errors' => []];
        }

        $isTemplate = $lname === 'template';
        $noEndTag = $selfCloseEffective || in_array($lname, Scanner::VOID, true);

        // Target-name, element and combination rules that don't depend on the
        // directive's expression are checked before its '=' and value (§5.2).
        $seenControl = [];
        $seenBind = [];
        $seenClass = false;
        $seenHtml = false;
        $staticNames = [];
        $staticClassCount = 0;
        foreach ($attrs as $attr) {
            $lower = strtolower($attr['name']);
            if (str_starts_with($lower, 'data-zt-')) {
                continue;
            }
            $staticNames[$lower] = true;
            if ($lower === 'class') {
                $staticClassCount++;
            }
        }

        foreach ($raw as $d) {
            $kind = $d['kind'];
            $attr = $d['attr'];
            $nameOff = $attr['nameStart'];
            if (in_array($kind, self::CONTROL, true)) {
                // for may combine with one if/unless; repeats, if+unless, and
                // elsif/else with any other control-flow directive are invalid
                // (§5.2), reported at the later directive.
                $invalid = isset($seenControl[$kind])
                    || ($kind === 'if' && isset($seenControl['unless']))
                    || ($kind === 'unless' && isset($seenControl['if']))
                    || (($kind === 'elsif' || $kind === 'else') && $seenControl !== [])
                    || (in_array($kind, ['if', 'unless', 'for'], true)
                        && (isset($seenControl['elsif']) || isset($seenControl['else'])));
                if ($invalid) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'conflicting control-flow directive');
                }
                $seenControl[$kind] = true;
            } elseif ($kind === 'bind') {
                $target = $d['target'];
                $tlower = strtolower($target);
                if ($target === '' || str_starts_with($tlower, 'data-zt-')
                    || AttributeCheck::bindForbidden($target, $lname)) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'invalid bind target: ' . $target);
                }
                if ($isTemplate) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'bind on <template>');
                }
                if (isset($seenBind[$tlower]) || ($tlower === 'class' && $seenClass)) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'repeated bind/class');
                }
                if (isset($staticNames[$tlower])) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'bind conflicts with static attribute');
                }
                $seenBind[$tlower] = true;
            } elseif ($kind === 'class') {
                if ($isTemplate) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'class on <template>');
                }
                if ($seenClass || isset($seenBind['class'])) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'repeated class');
                }
                if ($staticClassCount > 1) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'class with multiple static class attributes');
                }
                $seenClass = true;
            } elseif ($kind === 'html') {
                if ($noEndTag || Scanner::isSpecial($lname)) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'html on an element without content');
                }
                if ($seenHtml) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'repeated html');
                }
                $seenHtml = true;
            }
        }

        // A directive <template> may carry only directives (§5.2).
        if ($isTemplate) {
            foreach ($attrs as $attr) {
                $lower = strtolower($attr['name']);
                if (!str_starts_with($lower, 'data-zt-')) {
                    $errors[] = self::err('syntax-error', $attr['nameStart'], 'non-directive attribute on <template>');
                }
            }
        }

        // Pre-parse the for clause in the enclosing scope to learn the loop
        // variable, which is declared for the other directives (§5.2 Scope).
        $forClause = null;
        $loopDecls = $decls;
        foreach ($raw as $d) {
            if ($d['kind'] !== 'for') {
                continue;
            }
            $attr = $d['attr'];
            if ($attr['hasEquals'] && $attr['quote'] !== '') {
                [$chars, $offs, $decErrs, $brace] = self::decodeValue($src->text, $attr['valueStart'], $attr['valueEnd']);
                $forClause = ForClause::parse($chars, $offs, $attr['valueEnd'], $decls, $decErrs[0]['offset'] ?? -1, $appKeys);
                // Declared once "<identifier> in" has been parsed, even when
                // the collection expression then fails (§5.2 Scope).
                if ($forClause['var'] !== null && $forClause['inSeen']) {
                    $loopDecls[] = ['names' => [$forClause['var'], 'forloop'], 'from' => 0];
                }
            }
            break;
        }

        // Attribute syntax, then the expression (§5.2).
        $dirs = [];
        foreach ($raw as $d) {
            $kind = $d['kind'];
            $attr = $d['attr'];
            $nameOff = $attr['nameStart'];
            if ($kind === 'else') {
                if ($attr['hasEquals']) {
                    $errors[] = self::err('syntax-error', $attr['equalsOff'], 'data-zt-else takes no value');
                }
                $dirs[] = ['kind' => 'else', 'attr' => $attr, 'target' => null, 'expr' => null, 'exprOff' => $nameOff];
                continue;
            }
            if (!$attr['hasEquals']) {
                $errors[] = self::err('syntax-error', $nameOff, 'directive needs a value');
                $dirs[] = ['kind' => $kind, 'attr' => $attr, 'target' => $d['target'],
                    'expr' => null, 'exprOff' => $nameOff, 'clause' => null];
                continue;
            }
            if ($attr['quote'] === '') {
                // §5.2: an unquoted value *without* {{ is a syntax-error at its
                // first character. With {{ the value is not a directive expression
                // at all: the {{ is an invalid-interpolation (§6.3), already
                // reported by the scanner at its own position, so no syntax-error
                // at the value start is added (review L1).
                if (!isset($attr['interpOff'])) {
                    $errors[] = self::err('syntax-error', $attr['valueStart'], 'directive value must be quoted');
                }
                $dirs[] = ['kind' => $kind, 'attr' => $attr, 'target' => $d['target'],
                    'expr' => null, 'exprOff' => $nameOff, 'clause' => null];
                continue;
            }
            $vs = $attr['valueStart'];
            $ve = $attr['valueEnd'];
            [$chars, $offs, $decodeErrors, $braceOff] = self::decodeValue($src->text, $vs, $ve);
            foreach ($decodeErrors as $e) {
                $errors[] = $e;
            }
            if ($braceOff !== null) {
                $errors[] = self::err('invalid-interpolation', $braceOff, '{{ }} in a directive value');
            }
            // The expression is always parsed so an earlier error inside it
            // (e.g. an unclosed string) is still reported (§3 earliest wins).
            if ($kind === 'for') {
                $clause = $forClause ?? ForClause::parse($chars, $offs, $ve, $decls, $decodeErrors[0]['offset'] ?? -1, $appKeys);
                foreach ($clause['errors'] as $e) {
                    $errors[] = $e;
                }
                $dirs[] = ['kind' => 'for', 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $vs, 'clause' => $clause];
                continue;
            }
            $expr = new Expr($chars, $offs, $ve, $loopDecls, $decodeErrors[0]['offset'] ?? -1, $appKeys);
            $r = $expr->parse();
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
            $dirs[] = ['kind' => $kind, 'attr' => $attr, 'target' => $d['target'],
                'expr' => $r['node'], 'exprOff' => $r['startOff']];
        }
        return ['dirs' => $dirs, 'errors' => $errors];
    }

    /**
     * Decode the character references of a directive value once (§6.4),
     * tracking string literals so an unsupported reference is positioned at
     * the opening quote inside a string (else at its '&'), and finding the
     * first `{{` outside a string literal (§5.2). Returns
     * [chars, offsets, errors, braceOff].
     *
     * @return array{0: list<string>, 1: list<int>, 2: list<array>, 3: ?int}
     */
    public static function decodeValue(string $s, int $vs, int $ve): array
    {
        $chars = [];
        $offs = [];
        $errors = [];
        $braceOff = null;
        $inString = false;
        $quote = '';
        $escaped = false;
        $strStart = 0;
        $prevBrace = false;
        $i = $vs;
        while ($i < $ve) {
            [$c, $off, $bad, $i] = References::at($s, $i, $ve);
            if ($bad) {
                $errors[] = self::err('syntax-error', $inString ? $strStart : $off, 'unsupported character reference');
                $prevBrace = false;
                continue;
            }
            if ($c === '') {
                continue;
            }
            if ($inString) {
                if ($c === "\r" || $c === "\n") {
                    $inString = false; // unclosed string; Expr reports it (§5.4)
                } elseif ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === $quote) {
                    $inString = false;
                }
                $prevBrace = false;
            } elseif ($c === '"' || $c === "'") {
                $inString = true;
                $quote = $c;
                $strStart = $off;
                $escaped = false;
                $prevBrace = false;
            } elseif ($c === '{') {
                if ($prevBrace && $braceOff === null) {
                    $braceOff = $offs[count($offs) - 1]; // offset of the first '{'
                }
                $prevBrace = true;
            } else {
                $prevBrace = false;
            }
            $chars[] = $c;
            $offs[] = $off;
        }
        return [$chars, $offs, $errors, $braceOff];
    }

    private static function err(string $code, int $offset, string $message): array
    {
        return ['code' => $code, 'offset' => $offset, 'message' => $message];
    }
}