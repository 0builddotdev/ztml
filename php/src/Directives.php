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
    public static function parse(array $attrs, string $lname, bool $selfCloseEffective, array $decls, Source $src, array $appKeys = [], array $hostFilters = []): array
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
            if (!in_array($kind, ['if', 'elsif', 'else', 'unless', 'for', 'class', 'html',
                'fragment', 'snippet', 'render', 'slot', 'fill', 'json', 'json-merge', 'once',
                'push', 'stack'], true)) {
                continue; // unknown-directive already reported by the scanner (§6.2)
            }
            $raw[] = ['kind' => $kind, 'attr' => $attr, 'target' => null];
        }
        if ($raw === []) {
            return ['dirs' => [], 'errors' => [], 'block' => null, 'blockDecls' => null, 'attrDecls' => null];
        }

        $isTemplate = $lname === 'template';
        $noEndTag = $selfCloseEffective || in_array($lname, Scanner::VOID, true);

        // Target-name, element and combination rules that don't depend on the
        // directive's expression are checked before its '=' and value (§5.2).
        $seenControl = [];
        $seenBind = [];
        $seenClass = false;
        $seenContent = null; // at most one of html/render/slot (§5.2)
        $seenBlock = null;   // at most one of fragment/snippet/fill (§5.2)
        $seenOnce = false;   // data-zt-once (§5.7)
        $seenPush = false;   // data-zt-push (§5.7)
        $seenStack = false;  // data-zt-stack (§5.7)
        $seenAny = false;    // any directive seen so far (stack conflicts with all)
        $seenPushConflict = false; // a directive a later push may not combine with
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
            // push/stack combinations (§5.2, §5.7), reported at the later directive:
            // stack conflicts with any other directive; push with any directive
            // other than control-flow and once; both only on <template>.
            if ($kind === 'push' || $kind === 'stack') {
                if (!$isTemplate) {
                    $errors[] = self::err('invalid-directive', $nameOff, $kind . ' is only allowed on <template>');
                }
                if ($kind === 'stack') {
                    if ($seenAny) {
                        $errors[] = self::err('invalid-directive', $nameOff, 'stack with another directive');
                    }
                    $seenStack = true;
                } else {
                    if ($seenPush || $seenStack || $seenPushConflict) {
                        $errors[] = self::err('invalid-directive', $nameOff, 'conflicting push directive');
                    }
                    $seenPush = true;
                }
            } else {
                if ($seenStack) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'stack with another directive');
                }
                if ($seenPush && !in_array($kind, self::CONTROL, true) && $kind !== 'once') {
                    $errors[] = self::err('invalid-directive', $nameOff, 'push with ' . $kind);
                }
                if (!in_array($kind, self::CONTROL, true) && $kind !== 'once') {
                    $seenPushConflict = true;
                }
            }
            $seenAny = true;
            if (in_array($kind, self::CONTROL, true)) {
                // for may combine with one if/unless; repeats, if+unless, and
                // elsif/else with any other control-flow directive are invalid
                // (§5.2), reported at the later directive.
                $invalid = isset($seenControl[$kind])
                    || ($kind === 'if' && isset($seenControl['unless']))
                    || ($kind === 'unless' && isset($seenControl['if']))
                    || (($kind === 'elsif' || $kind === 'else') && $seenControl !== [])
                    || (in_array($kind, ['if', 'unless', 'for'], true)
                        && (isset($seenControl['elsif']) || isset($seenControl['else'])))
                    // snippet/fill may not combine with a control-flow directive (§5.2).
                    || $seenBlock === 'snippet' || $seenBlock === 'fill';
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
            } elseif ($kind === 'html' || $kind === 'render' || $kind === 'slot') {
                // Content-setting directives need an element with content, and at
                // most one of html/render/slot may stand on a start tag (§5.2).
                if ($noEndTag || Scanner::isSpecial($lname)) {
                    $errors[] = self::err('invalid-directive', $nameOff, $kind . ' on an element without content');
                }
                if ($seenContent !== null) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'more than one content directive');
                }
                if ($kind === 'slot' && $seenOnce) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'once with slot');
                }
                $seenContent = $kind;
            } elseif ($kind === 'json' || $kind === 'json-merge') {
                // A JSON script must be a <script> with exactly one allowed type
                // (§7.2); at most one content directive on the tag (§5.2).
                if (!self::validJsonScript($lname, $attrs, $src->text)) {
                    $errors[] = self::err('invalid-directive', $nameOff, $kind . ' needs a script with a JSON type');
                }
                if ($seenContent !== null) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'more than one content directive');
                }
                $seenContent = $kind;
            } elseif ($kind === 'fragment' || $kind === 'snippet' || $kind === 'fill') {
                // At most one of fragment/snippet/fill; snippet/fill may not
                // combine with control-flow (§5.2). Reported at the later one.
                if ($seenBlock !== null) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'more than one of fragment/snippet/fill');
                }
                if (($kind === 'snippet' || $kind === 'fill') && $seenControl !== []) {
                    $errors[] = self::err('invalid-directive', $nameOff, $kind . ' with a control-flow directive');
                }
                if ($seenOnce) {
                    $errors[] = self::err('invalid-directive', $nameOff, 'once with ' . $kind);
                }
                $seenBlock = $kind;
            } elseif ($kind === 'once') {
                // once conflicts with fragment/snippet/fill/slot and a repeated
                // once (§5.2, §5.7); it may combine with control-flow, class,
                // bind, html, render and json. Reported at the later directive.
                if ($seenOnce || $seenBlock !== null || $seenContent === 'slot') {
                    $errors[] = self::err('invalid-directive', $nameOff, 'conflicting once directive');
                }
                $seenOnce = true;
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
        $outerDecls = $decls;
        foreach ($raw as $d) {
            if ($d['kind'] !== 'for') {
                continue;
            }
            $attr = $d['attr'];
            if ($attr['hasEquals'] && $attr['quote'] !== '') {
                [$chars, $offs, $decErrs, $brace] = self::decodeValue($src->text, $attr['valueStart'], $attr['valueEnd']);
                $forClause = ForClause::parse($chars, $offs, $attr['valueEnd'], $decls, $decErrs[0]['offset'] ?? -1, $appKeys, $hostFilters);
                // Declared once "<identifier> in" has been parsed, even when
                // the collection expression then fails (§5.2 Scope).
                if ($forClause['var'] !== null && $forClause['inSeen']) {
                    Expr::declare($outerDecls, [$forClause['var'], 'forloop'], 0);
                }
            }
            break;
        }

        // A fragment/snippet isolates a block (§5.6): its content and its non-
        // control-flow attributes see only its inputs, $app and what is declared
        // inside. The first fragment/snippet directive decides the block scope;
        // inputs parsed before a syntax-error still count. Parse them here so the
        // scope is known before the other attributes and the content are read.
        $block = null;       // the first fragment/snippet: kind, name, nameOff, inputs
        $blockDecls = null;  // the isolated scope, or null when not a block element
        $blockParsed = [];   // attr nameStart => parsed value, to avoid parsing twice
        foreach ($raw as $d) {
            if ($d['kind'] !== 'fragment' && $d['kind'] !== 'snippet') {
                continue;
            }
            $attr = $d['attr'];
            $parsed = null;
            $blockErrors = [];
            if ($attr['hasEquals'] && $attr['quote'] !== '') {
                [$chars, $offs, $decErrs, $braceOff] = self::decodeValue($src->text, $attr['valueStart'], $attr['valueEnd']);
                foreach ($decErrs as $e) {
                    $blockErrors[] = $e;
                }
                if ($braceOff !== null) {
                    $blockErrors[] = self::err('invalid-interpolation', $braceOff, '{{ }} in a directive value');
                }
                $decodeErr = $decErrs[0]['offset'] ?? -1;
                // Fragment input values see the outer scope; snippet defaults see
                // only the earlier snippet inputs (Blocks/Expr handle the override).
                $parsed = $d['kind'] === 'fragment'
                    ? Blocks::parseFragment($chars, $offs, $attr['valueEnd'], $outerDecls, $decodeErr, $appKeys, $hostFilters)
                    : Blocks::parseSnippet($chars, $offs, $attr['valueEnd'], $outerDecls, $decodeErr, $appKeys, $hostFilters);
                foreach ($parsed['errors'] as $e) {
                    $blockErrors[] = $e;
                }
            }
            $blockParsed[$attr['nameStart']] = ['parsed' => $parsed, 'errors' => $blockErrors];
            if ($block === null) {
                $block = [
                    'kind' => $d['kind'],
                    'name' => $parsed['name'] ?? null,
                    'nameOff' => $parsed['nameOff'] ?? $attr['nameStart'],
                    'inputs' => $parsed['inputs'] ?? [],
                ];
                $blockDecls = array_fill_keys(array_column($block['inputs'], 'name'), 0);
            }
        }

        // A fill declares inputs that its content and non-control-flow attributes
        // see on top of the caller scope (§5.6); they hide caller variables of the
        // same name. Conditions/loops on the tag don't see them (and are invalid).
        $fillNames = null;
        $fillParsed = [];
        foreach ($raw as $d) {
            if ($d['kind'] !== 'fill') {
                continue;
            }
            $attr = $d['attr'];
            $parsed = null;
            $fillErrors = [];
            if ($attr['hasEquals'] && $attr['quote'] !== '') {
                [$chars, $offs, $decErrs, $braceOff] = self::decodeValue($src->text, $attr['valueStart'], $attr['valueEnd']);
                foreach ($decErrs as $e) {
                    $fillErrors[] = $e;
                }
                if ($braceOff !== null) {
                    $fillErrors[] = self::err('invalid-interpolation', $braceOff, '{{ }} in a directive value');
                }
                $parsed = Blocks::parseFill($chars, $offs, $attr['valueEnd'], $outerDecls, $decErrs[0]['offset'] ?? -1, $appKeys, $hostFilters);
                foreach ($parsed['errors'] as $e) {
                    $fillErrors[] = $e;
                }
            }
            $fillParsed[$attr['nameStart']] = ['parsed' => $parsed, 'errors' => $fillErrors];
            if ($fillNames === null) {
                $fillNames = $parsed !== null ? array_column($parsed['inputs'], 'name') : [];
            }
        }
        // The scope for non-control-flow attributes and the content (§5.6). The
        // first of fragment/snippet/fill on the tag decides: a fragment/snippet
        // isolates its block inputs; a fill adds its inputs to the caller scope
        // (the scope passed in, without the fill's own loop variable).
        $firstScopeKind = null;
        foreach ($raw as $d) {
            if (in_array($d['kind'], ['fragment', 'snippet', 'fill'], true)) {
                $firstScopeKind = $d['kind'];
                break;
            }
        }
        if ($firstScopeKind === 'fragment' || $firstScopeKind === 'snippet') {
            $attrDecls = $blockDecls;
        } elseif ($firstScopeKind === 'fill') {
            $attrDecls = $decls;
            Expr::declare($attrDecls, $fillNames ?? [], 0);
        } else {
            $attrDecls = $outerDecls;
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
                if ($kind === 'slot') {
                    // The unnamed slot: data-zt-slot may have no = and value (§5.6).
                    $dirs[] = ['kind' => 'slot', 'attr' => $attr, 'target' => null, 'expr' => null,
                        'exprOff' => $nameOff, 'clause' => null,
                        'slotName' => null, 'slotNameOff' => $nameOff, 'inputs' => []];
                    continue;
                }
                $errors[] = self::err('syntax-error', $nameOff, 'directive needs a value');
                $dirs[] = self::emptyDir($kind, $attr, $d, $nameOff);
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
                $dirs[] = self::emptyDir($kind, $attr, $d, $nameOff);
                continue;
            }
            $vs = $attr['valueStart'];
            $ve = $attr['valueEnd'];
            // fragment/snippet were parsed in the block-detection pass above.
            if ($kind === 'fragment' || $kind === 'snippet') {
                $bp = $blockParsed[$nameOff];
                foreach ($bp['errors'] as $e) {
                    $errors[] = $e;
                }
                $parsed = $bp['parsed'];
                $dirs[] = ['kind' => $kind, 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $nameOff, 'clause' => null,
                    'blockName' => $parsed['name'] ?? null, 'blockNameOff' => $parsed['nameOff'] ?? $nameOff,
                    'inputs' => $parsed['inputs'] ?? []];
                continue;
            }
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
                $clause = $forClause ?? ForClause::parse($chars, $offs, $ve, $decls, $decodeErrors[0]['offset'] ?? -1, $appKeys, $hostFilters);
                foreach ($clause['errors'] as $e) {
                    $errors[] = $e;
                }
                $dirs[] = ['kind' => 'for', 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $vs, 'clause' => $clause];
                continue;
            }
            // Control-flow sees the outer scope; the other directives see the
            // element's attribute scope (block isolation / fill inputs / outer).
            $scope = in_array($kind, ['if', 'unless', 'elsif'], true) ? $outerDecls : $attrDecls;
            if ($kind === 'render') {
                $r = Blocks::parseRender($chars, $offs, $ve, $scope, $decodeErrors[0]['offset'] ?? -1, $appKeys, $hostFilters);
                foreach ($r['errors'] as $e) {
                    $errors[] = $e;
                }
                $dirs[] = ['kind' => 'render', 'attr' => $attr, 'target' => $r['target'],
                    'targetOff' => $r['targetOff'], 'expr' => null, 'exprOff' => $nameOff,
                    'clause' => null, 'inputs' => $r['inputs']];
                continue;
            }
            if ($kind === 'slot') {
                $r = Blocks::parseSlot($chars, $offs, $ve, $scope, $decodeErrors[0]['offset'] ?? -1, $appKeys, $hostFilters);
                foreach ($r['errors'] as $e) {
                    $errors[] = $e;
                }
                $dirs[] = ['kind' => 'slot', 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $nameOff, 'clause' => null,
                    'slotName' => $r['name'], 'slotNameOff' => $r['nameOff'], 'inputs' => $r['inputs']];
                continue;
            }
            if ($kind === 'fill') {
                $fp = $fillParsed[$nameOff];
                foreach ($fp['errors'] as $e) {
                    $errors[] = $e;
                }
                $parsed = $fp['parsed'];
                $dirs[] = ['kind' => 'fill', 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $nameOff, 'clause' => null,
                    'fillName' => $parsed['name'] ?? null, 'fillNameOff' => $parsed['nameOff'] ?? $nameOff,
                    'inputs' => $parsed['inputs'] ?? []];
                continue;
            }
            if ($kind === 'once') {
                // A once key is a single block_name (§5.7); no expression, no scope.
                $r = Blocks::parseKeyName($chars, $offs, $ve);
                foreach ($r['errors'] as $e) {
                    $errors[] = $e;
                }
                $dirs[] = ['kind' => 'once', 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $nameOff, 'clause' => null,
                    'onceKey' => $r['name'], 'onceKeyOff' => $r['nameOff']];
                continue;
            }
            if ($kind === 'push' || $kind === 'stack') {
                // A push/stack name is a single block_name (§5.7); no expression.
                $r = Blocks::parseKeyName($chars, $offs, $ve);
                foreach ($r['errors'] as $e) {
                    $errors[] = $e;
                }
                $dirs[] = ['kind' => $kind, 'attr' => $attr, 'target' => null, 'expr' => null,
                    'exprOff' => $nameOff, 'clause' => null,
                    'pushName' => $kind === 'push' ? $r['name'] : null,
                    'stackName' => $kind === 'stack' ? $r['name'] : null,
                    'keyNameOff' => $r['nameOff']];
                continue;
            }
            $expr = new Expr($chars, $offs, $ve, $scope, $decodeErrors[0]['offset'] ?? -1, $appKeys, $hostFilters);
            $r = $expr->parse();
            foreach ($r['errors'] as $e) {
                $errors[] = $e;
            }
            $dirs[] = ['kind' => $kind, 'attr' => $attr, 'target' => $d['target'],
                'expr' => $r['node'], 'exprOff' => $r['startOff']];
        }
        return ['dirs' => $dirs, 'errors' => $errors, 'block' => $block,
            'blockDecls' => $blockDecls, 'attrDecls' => $attrDecls];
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
                if (!$inString) {
                    // A token that doesn't fit, so that it doesn't join its neighbors (§6.4).
                    $chars[] = "\0";
                    $offs[] = $off;
                }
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

    /** A directive whose value is absent or unquoted: no expression, but the
     *  block/render fields are present so later passes can read them safely. */
    private static function emptyDir(string $kind, array $attr, array $d, int $nameOff): array
    {
        $dir = ['kind' => $kind, 'attr' => $attr, 'target' => $d['target'],
            'expr' => null, 'exprOff' => $nameOff, 'clause' => null];
        if ($kind === 'fragment' || $kind === 'snippet') {
            $dir['blockName'] = null;
            $dir['blockNameOff'] = $nameOff;
            $dir['inputs'] = [];
        }
        if ($kind === 'render') {
            $dir['target'] = null;
            $dir['targetOff'] = $nameOff;
            $dir['inputs'] = [];
        }
        if ($kind === 'slot') {
            $dir['slotName'] = null;
            $dir['slotNameOff'] = $nameOff;
            $dir['inputs'] = [];
        }
        if ($kind === 'fill') {
            $dir['fillName'] = null;
            $dir['fillNameOff'] = $nameOff;
            $dir['inputs'] = [];
        }
        if ($kind === 'once') {
            $dir['onceKey'] = null;
            $dir['onceKeyOff'] = $nameOff;
        }
        if ($kind === 'push' || $kind === 'stack') {
            $dir['pushName'] = null;
            $dir['stackName'] = null;
            $dir['keyNameOff'] = $nameOff;
        }
        return $dir;
    }

    /** Whether a start tag is a <script> with exactly one type attribute whose
     *  raw value (before reference decoding, ASCII-case-insensitive) is one of the
     *  JSON script types (§7.2). Only attributes read before a tag syntax error
     *  are in $attrs. */
    private static function validJsonScript(string $lname, array $attrs, string $text): bool
    {
        if ($lname !== 'script') {
            return false;
        }
        $count = 0;
        $value = null;
        foreach ($attrs as $a) {
            $lower = strtolower($a['name']);
            if (str_starts_with($lower, 'data-zt-')) {
                continue;
            }
            if ($lower === 'type') {
                $count++;
                $value = $a['hasEquals'] ? substr($text, $a['valueStart'], $a['valueEnd'] - $a['valueStart']) : '';
            }
        }
        if ($count !== 1) {
            return false;
        }
        return in_array(strtolower($value), ['application/json', 'application/ld+json', 'importmap', 'speculationrules'], true);
    }

    private static function err(string $code, int $offset, string $message): array
    {
        return ['code' => $code, 'offset' => $offset, 'message' => $message];
    }
}