<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Builds the tree AST (§5.2) from the scanner's flat tokens: directive
 * elements, sibling chains, nesting checks, the whitespace "unit" rule and
 * start-tag attribute stripping. Compile errors are collected with offsets so
 * §3 can report the earliest. The tree holds no data; the Renderer walks it.
 *
 * Node kinds: raw, interp, attrvalue, text, element, chain.
 */
final class TreeBuilder
{
    private array $errors = [];
    private bool $mismatch = false;
    private bool $badSelfClose = false;
    /** @var list<array{0: int, 1: int}> the units of the statement comments, and how far they reach */
    private array $removed = [];
    private array $removedReach = [];
    private array $propsDecls;
    private int $n;
    private int $len;
    private string $s;
    /** @var ?array the parsed @props declarations (names + defaults) for render. */
    private ?array $propsInfo = null;
    /** @var array<string, array> block name => fragment/snippet definition (§5.6). */
    private array $blocks = [];
    /** @var list<array> data-zt-render targets to resolve once all files are read. */
    private array $renders = [];
    /** @var list<string> stack of enclosing fragment/snippet names (slot ownership). */
    private array $blockStack = [];
    /** @var list<array{start: int, isRender: bool}> stack of enclosing directive elements. */
    private array $dirStack = [];
    /** @var ?array the file's @layout (target, inputs, content offset), or null. */
    private ?array $layout = null;
    private bool $layoutSeen = false;
    /** Whether this file has a data-zt-push (§5.6 file-run-into). */
    private bool $hasPush = false;
    /** @var ?array the running scope at the @layout (what layout fills see). */
    private ?array $layoutDecls = null;
    /** @var list<array> slot descriptors: owner (block name or null=file), name, node, inputs. */
    private array $slots = [];
    /** @var list<array> fill descriptors: target (render start or null=layout), name, node, inputs. */
    private array $fills = [];
    /** @var array<string, array<string, bool>> fills seen per render/layout (duplicate check). */
    private array $seenFills = [];

    public function __construct(
        private readonly Source $src,
        private readonly array $tokens,
        private readonly Scanner $scanner,
        ?array $props,
        private readonly bool $aborted,
        private readonly bool $breakOff = false,
        private readonly array $appKeys = [],
        /** @var list<int> the tokens of the start tags that are never closed */
        private readonly array $open = [],
        /** @var list<Plugin> */
        private readonly array $plugins = [],
        /** @var array<string, true> */
        private readonly array $pluginOnSet = [],
        /** @var list<string> */
        private readonly array $hostFilters = [],
    ) {
        $this->n = count($tokens);
        $this->s = $src->text;
        $this->len = strlen($this->s);
        $this->parseProps($props);
        foreach ($tokens as $t) {
            if ($t['kind'] === 'comment' && $t['statement']) {
                $this->removed[] = [$t['unitStart'], $t['unitEnd']];
            }
        }
        usort($this->removed, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $this->removedReach = self::reach($this->removed);
    }

    /**
     * Parse the @props declaration list (§5.3) in its own region. Defaults see
     * $app and the names before them. The names are declared from the @props
     * offset onward; the defaults are kept for render-time evaluation.
     */
    private function parseProps(?array $props): void
    {
        if ($props === null) {
            $this->propsDecls = [];
            return;
        }
        [$chars, $offs] = $this->rawChars($props['contentStart'], $props['contentEnd']);
        $expr = new Expr($chars, $offs, $props['contentEnd'], [], -1, $this->appKeys, $this->hostFilters);
        $r = $expr->parseProps();
        foreach ($r['errors'] as $e) {
            $this->errors[] = $e;
        }
        $this->propsDecls = array_fill_keys($r['names'], $props['offset']);
        $this->propsInfo = ['names' => $r['names'], 'decls' => $r['decls'], 'offset' => $props['offset']];
    }

    /**
     * Split raw template bytes in [$start,$end) into code points with their byte
     * offsets, WITHOUT decoding character references: statement comments are not
     * reference-decoded (§6.4).
     *
     * @return array{0: list<string>, 1: list<int>}
     */
    private function rawChars(int $start, int $end): array
    {
        $chars = [];
        $offs = [];
        $i = $start;
        while ($i < $end) {
            $b = ord($this->s[$i]);
            $len = $b < 0x80 ? 1 : ($b < 0xE0 ? 2 : ($b < 0xF0 ? 3 : 4));
            if ($b < 0x80 || $b > 0xF4) {
                $len = 1;
            }
            $len = min($len, $end - $i);
            $chars[] = substr($this->s, $i, $len);
            $offs[] = $i;
            $i += $len;
        }
        return [$chars, $offs];
    }

    /** @return array{nodes: list<array>, errors: list<array>} */
    public function build(): array
    {
        $pos = 0;
        $decls = $this->propsDecls;
        $nodes = $this->children($pos, null, $decls, false);
        $nodes = $this->buildChains($nodes);
        $this->applyCoverage($nodes, $this->removed);
        $this->eofCheck();
        $this->collectBlocks($nodes);
        if ($this->layout !== null) {
            // Whether the content after @layout counts as empty (§5.6 unnamed slot).
            foreach ($nodes as $i => $n) {
                if ($n['kind'] === 'layout') {
                    $empty = true;
                    foreach (array_slice($nodes, $i + 1) as $c) {
                        if (!$this->emptyContentNode($c)) {
                            $empty = false;
                            break;
                        }
                    }
                    $this->layout['contentEmpty'] = $empty;
                    break;
                }
            }
        }
        return ['nodes' => $nodes, 'errors' => $this->errors, 'props' => $this->propsInfo,
            'blocks' => $this->blocks, 'renders' => $this->renders,
            'slots' => $this->slots, 'fills' => $this->fills, 'layout' => $this->layout,
            'hasPush' => $this->hasPush];
    }

    private function err(string $code, int $off, string $msg): void
    {
        $this->errors[] = ['code' => $code, 'offset' => $off, 'message' => $msg];
    }

    /** Parse an interpolation's expression in the given scope (§5.4). */
    private function interpNode(array $interp, array $decls): array
    {
        if (isset($interp['node'])) {
            return ['kind' => 'interp', 'node' => $interp['node'], 'off' => $interp['off'],
                'attrName' => $interp['attrName']];
        }
        $expr = new Expr($interp['chars'], $interp['offsets'], $interp['exprEnd'], $decls,
            $interp['decodeErrorOff'] ?? -1, $this->appKeys, $this->hostFilters);
        $r = $expr->parse();
        foreach ($r['errors'] as $e) {
            $this->errors[] = $e;
        }
        return ['kind' => 'interp', 'node' => $r['node'], 'off' => $r['startOff'],
            'attrName' => $interp['attrName']];
    }

    /** Pre-parse a start tag's interpolations so checks can use their nodes. */
    private function parseStartInterps(array &$t, array $decls): void
    {
        foreach ($t['interps'] as &$interp) {
            $expr = new Expr($interp['chars'], $interp['offsets'], $interp['exprEnd'], $decls,
                $interp['decodeErrorOff'] ?? -1, $this->appKeys, $this->hostFilters);
            $r = $expr->parse();
            $syntaxError = false;
            foreach ($r['errors'] as $e) {
                $this->errors[] = $e;
                if ($e['code'] === 'syntax-error') {
                    $syntaxError = true;
                }
            }
            $interp['node'] = $r['node'];
            $interp['off'] = $r['startOff'];
            $interp['syntaxError'] = $syntaxError;
        }
        unset($interp);
    }

    /**
     * Parse siblings until EOF or the end tag closing $stopName. $strict is true
     * inside a directive element or a noscript/svg/math element (proper nesting
     * required, §5.2, §6.2).
     */
    private function children(int &$pos, ?string $stopName, array &$decls, bool $strict): array
    {
        $nodes = [];
        while ($pos < $this->n) {
            $t = $this->tokens[$pos];
            if ($t['kind'] === 'end') {
                if ($stopName !== null && strtolower($t['name']) === $stopName) {
                    return $nodes; // leave the end tag for the caller to consume
                }
                if ($strict) {
                    $this->err('syntax-error', $t['start'], 'end tag does not match the innermost open element');
                    $this->mismatch = true;
                }
                $nodes[] = $this->rawNode($t['start'], $t['end']);
                $pos++;
                continue;
            }
            if ($t['kind'] === 'start') {
                $nodes[] = $this->element($pos, $decls, $strict);
                continue;
            }
            $nodes[] = $this->nonElement($pos, $decls);
            continue;
        }
        return $nodes;
    }

    /** Parse one element (start tag at $pos). Consumes its end tag when present. */
    private function element(int &$pos, array &$decls, bool $strict): array
    {
        $t = $this->tokens[$pos];
        $pos++;
        $lname = $t['lname'];
        $selfCloseEff = $t['closesItself'];

        // A fill sees the scope around its data-zt-render element (or the @layout),
        // not the running content scope (§5.6): content @assigns and the fill's own
        // loop variable are not visible to it. In a wrong place, it sees what is
        // declared around its element.
        $baseDecls = $decls;
        foreach ($t['attrs'] as $a) {
            if (strtolower($a['name']) === 'data-zt-fill') {
                $around = $this->dirStack !== [] ? $this->dirStack[count($this->dirStack) - 1] : null;
                if ($around === null) {
                    $baseDecls = $this->layoutDecls ?? $decls;
                } elseif ($around['isRender']) {
                    $baseDecls = $around['decls'];
                }
                break;
            }
        }

        $dirsRes = Directives::parse($t['attrs'], $lname, $selfCloseEff, $baseDecls, $this->src, $this->appKeys, $this->hostFilters);
        foreach ($dirsRes['errors'] as $e) {
            $this->errors[] = $e;
        }
        $dirs = $dirsRes['dirs'];
        $attrDecls = $dirsRes['attrDecls'];
        $isDirective = $dirs !== [];
        $isTemplate = $lname === 'template';

        // A non-void directive element that does not self-close may not carry a
        // '/' directly before '>' (§5.2). <template> never self-closes.
        if ($isDirective && !$t['void'] && $t['selfClose'] && !$selfCloseEff) {
            $this->err('syntax-error', $t['slashOff'], 'directive element cannot self-close here');
            // The element's structure is unknown, so the EOF check is skipped (§5.2).
            $this->badSelfClose = true;
        }

        // Loop scope: the loop variable and forloop are declared for the other
        // attributes and the content, but not the collection/limit/offset (§5.2).
        $forDir = null;
        foreach ($dirs as $d) {
            if ($d['kind'] === 'for') {
                $forDir = $d;
                break;
            }
        }
        // A directive element scopes @assign to its content (a copy of the scope);
        // an ordinary element does not, so assigns inside it leak out (§5.3). The
        // attribute scope from Directives already carries the loop variable, the
        // isolated block inputs (§5.6) or the fill inputs as appropriate.
        if ($isDirective) {
            $innerDecls = $attrDecls;
        } else {
            $innerDecls = &$decls;
        }

        // A '/' only self-closes in svg/math context (§5.2); elsewhere the
        // element stays open and needs a matching end tag inside a directive.
        $noContent = $t['void'] || $selfCloseEff;

        // data-zt-html: only whitespace may stand between start and end tag.
        // Checked on the raw bytes before children are parsed, so a tag that
        // breaks off later can't hide an earlier content error (§3; review F3).
        $htmlDir = null;
        foreach ($dirs as $d) {
            if ($d['kind'] === 'html') {
                $htmlDir = $d;
                break;
            }
        }
        if ($htmlDir !== null && !$noContent) {
            $j = $t['end'];
            while ($j < $this->len && Scanner::ws($this->s[$j])) {
                $j++;
            }
            if ($j < $this->len && !$this->isMatchingEndTag($j, $lname)) {
                $this->err('syntax-error', $j, 'data-zt-html content must be whitespace');
            }
        }

        // Identify this element's block/render/slot/fill directives (§5.6).
        $blockDir = null;
        $renderDir = null;
        $slotDir = null;
        $fillDir = null;
        $jsonDir = null;
        $mergeDir = null;
        $onceDir = null;
        $pushDir = null;
        $stackDir = null;
        foreach ($dirs as $d) {
            if (($d['kind'] === 'fragment' || $d['kind'] === 'snippet') && $blockDir === null) {
                $blockDir = $d;
            }
            if ($d['kind'] === 'render' && $renderDir === null) {
                $renderDir = $d;
            }
            if ($d['kind'] === 'slot' && $slotDir === null) {
                $slotDir = $d;
            }
            if ($d['kind'] === 'fill' && $fillDir === null) {
                $fillDir = $d;
            }
            if ($d['kind'] === 'json' && $jsonDir === null) {
                $jsonDir = $d;
            }
            if ($d['kind'] === 'json-merge' && $mergeDir === null) {
                $mergeDir = $d;
            }
            if ($d['kind'] === 'once' && $onceDir === null) {
                $onceDir = $d;
            }
            if ($d['kind'] === 'push' && $pushDir === null) {
                $pushDir = $d;
                $this->hasPush = true;
            }
            if ($d['kind'] === 'stack' && $stackDir === null) {
                $stackDir = $d;
            }
        }

        // §6.2: markup from another place isn't checked for the place where it is
        // output, so data-zt-render/slot/push/stack are an invalid-directive on or
        // anywhere inside an open noscript, svg or math element, also in a
        // foreignObject. This looks only at the file itself (§5.2, §5.7).
        $movedForbidden = ($t['inNoscript'] ?? false) || ($t['inGraphic'] ?? false)
            || in_array($lname, ['noscript', 'svg', 'math'], true);
        foreach ([$renderDir, $slotDir, $pushDir, $stackDir] as $pd) {
            if ($pd !== null && $movedForbidden) {
                $this->err('invalid-directive', $pd['attr']['nameStart'], 'render/slot/push/stack in noscript or svg/math');
            }
        }

        // §5.7: a stack's body must be only whitespace (§6); any other character
        // (including a {{) is a syntax-error at that character, also if the end tag
        // is missing. Checked on the raw bytes before children are parsed, exactly
        // as for data-zt-html, so a tag that breaks off later can't hide it (§3).
        if ($stackDir !== null && !$noContent) {
            $j = $t['end'];
            while ($j < $this->len && Scanner::ws($this->s[$j])) {
                $j++;
            }
            if ($j < $this->len && !$this->isMatchingEndTag($j, $lname)) {
                $this->err('syntax-error', $j, 'data-zt-stack body must be whitespace');
            }
        }

        // Slot ownership: the innermost fragment/snippet around it (or on its
        // element), else the file (§5.6). Push this block before reading children.
        $pushedBlock = false;
        if ($blockDir !== null && $blockDir['blockName'] !== null) {
            $this->blockStack[] = $blockDir['blockName'];
            $pushedBlock = true;
        }
        $slotOwner = $this->blockStack !== [] ? $this->blockStack[count($this->blockStack) - 1] : null;

        // Fill placement (§5.6): the innermost directive element around it must be
        // the data-zt-render one; with none around it, the file must have @layout.
        $fillTarget = null;
        $fillOk = true;
        if ($fillDir !== null) {
            if ($this->dirStack !== []) {
                $top = $this->dirStack[count($this->dirStack) - 1];
                if ($top['isRender']) {
                    $fillTarget = $top['start'];
                } else {
                    $fillOk = false;
                }
            } elseif (!$this->layoutSeen) {
                $fillOk = false;
            }
            if (!$fillOk) {
                $this->err('invalid-directive', $fillDir['attr']['nameStart'], 'data-zt-fill in an invalid place');
            }
        }
        // Push this directive element so nested fills see it as their ancestor.
        $pushedDir = false;
        if ($isDirective) {
            $this->dirStack[] = ['start' => $t['start'], 'isRender' => $renderDir !== null, 'decls' => $innerDecls];
            $pushedDir = true;
        }

        $children = [];
        $endTag = null;
        if (!$noContent) {
            // Proper nesting is required inside a directive element and inside a
            // noscript/svg/math element, and so is it for everything they contain
            // (§5.2, §6.2).
            $childStrict = $strict || $isDirective || self::strictNesting($lname);
            $children = $this->children($pos, $lname, $innerDecls, $childStrict);
            $children = $this->buildChains($children);
            if ($pos < $this->n && $this->tokens[$pos]['kind'] === 'end'
                && strtolower($this->tokens[$pos]['name']) === $lname) {
                $endTag = $this->tokens[$pos];
                $pos++;
            }
        }
        if ($pushedDir) {
            array_pop($this->dirStack);
        }
        if ($pushedBlock) {
            array_pop($this->blockStack);
        }

        // JSON script bodies (§7.2): data-zt-json needs an empty/whitespace body;
        // data-zt-json-merge's body is one JSON object parsed at compile time.
        $mergeBody = null;
        if (($jsonDir !== null || $mergeDir !== null) && ($t['specialEnd'] ?? -1) >= 0) {
            $cs = $t['end'];
            $ce = $t['specialEnd'];
            if ($jsonDir !== null) {
                for ($j = $cs; $j < $ce; $j++) {
                    $c = $this->s[$j];
                    if ($c === '{' && $j + 1 < $ce && $this->s[$j + 1] === '{') {
                        $this->err('invalid-interpolation', $j, '{{ }} in a JSON script body');
                        break;
                    }
                    if ($c === '<' && substr($this->s, $j, 4) === '<!--') {
                        $this->err('syntax-error', $j, '<!-- in a JSON script body');
                        break;
                    }
                    if (!Scanner::ws($c)) {
                        $this->err('syntax-error', $j, 'data-zt-json body must be whitespace');
                        break;
                    }
                }
            }
            if ($mergeDir !== null) {
                $r = JsonScript::parseBody($this->s, $cs, $ce, $ce);
                foreach ($r['errors'] as $e) {
                    $this->errors[] = $e;
                }
                $mergeBody = $r['value'];
            }
        }

        // A directive element's start tag directly after a '<' in text (§5.2).
        if ($isDirective && $t['start'] > 0 && $this->s[$t['start'] - 1] === '<') {
            $this->err('syntax-error', $t['start'], 'directive element directly after "<"');
        }
        // A '<' in text directly before a directive <template>'s end tag (§5.2).
        if ($isDirective && $isTemplate && $endTag !== null
            && $endTag['start'] > 0 && $this->s[$endTag['start'] - 1] === '<') {
            $this->err('syntax-error', $endTag['start'], '"<" directly before </template>');
        }

        // A '<' in text directly before a data-zt-render element's end tag (§5.6):
        // the content moves to another place, so it could turn into a tag.
        if ($renderDir !== null && $endTag !== null
            && $endTag['start'] > 0 && $this->s[$endTag['start'] - 1] === '<') {
            $this->err('syntax-error', $endTag['start'], '"<" directly before the end tag of a data-zt-render element');
        }

        $this->parseStartInterps($t, $innerDecls);
        $node = $this->buildElementNode($t, $dirs, $isDirective, $isTemplate,
            $children, $endTag, $innerDecls, $forDir, $htmlDir, $this->tokens[$pos - 1]['end']);
        $node['blockDir'] = $blockDir;
        $node['renderDir'] = $renderDir;
        $node['slotDir'] = $slotDir;
        $node['slotOwner'] = $slotOwner;
        $node['fillDir'] = $fillDir;
        $node['fillTarget'] = $fillTarget;
        $node['fillOk'] = $fillOk;
        $node['jsonDir'] = $jsonDir;
        $node['mergeDir'] = $mergeDir;
        $node['mergeBody'] = $mergeBody;
        $node['onceKey'] = $onceDir !== null ? $onceDir['onceKey'] : null;
        $node['pushDir'] = $pushDir;
        $node['stackDir'] = $stackDir;
        return $node;
    }

    /**
     * Collect the blocks and render targets (§5.6) from the finished tree, after
     * unit coverage is applied so a block's body renders exactly as it would in
     * place. Block names belong to the whole file and are case-sensitive; two
     * blocks with one name are a duplicate-declaration at the later name.
     */
    private function collectBlocks(array $nodes): void
    {
        foreach ($nodes as $node) {
            if ($node['kind'] === 'element') {
                $bd = $node['blockDir'];
                if ($bd !== null && $bd['blockName'] !== null) {
                    $name = $bd['blockName'];
                    if (isset($this->blocks[$name])) {
                        $this->err('duplicate-declaration', $bd['blockNameOff'], 'duplicate block name: ' . $name);
                    } else {
                        $this->blocks[$name] = [
                            'kind' => $bd['kind'], 'inputs' => $bd['inputs'],
                            'nameOff' => $bd['blockNameOff'], 'node' => $node, 'slots' => [],
                        ];
                    }
                }
                $rd = $node['renderDir'];
                if ($rd !== null && $rd['target'] !== null) {
                    $this->renders[] = [
                        'target' => $rd['target'], 'targetOff' => $rd['targetOff'],
                        'inputs' => $rd['inputs'], 'node' => $node, 'start' => $node['start'],
                        'contentEmpty' => $this->contentIsEmpty($node),
                    ];
                }
                $sd = $node['slotDir'];
                if ($sd !== null) {
                    $this->slots[] = ['owner' => $node['slotOwner'], 'name' => $sd['slotName'],
                        'nameOff' => $sd['slotNameOff'], 'node' => $node, 'inputs' => $sd['inputs']];
                }
                $fd = $node['fillDir'];
                if ($fd !== null && $node['fillOk'] && $fd['fillName'] !== null) {
                    $key = $node['fillTarget'] === null ? 'layout' : (string) $node['fillTarget'];
                    if (isset($this->seenFills[$key][$fd['fillName']])) {
                        $this->err('duplicate-declaration', $fd['fillNameOff'], 'duplicate fill: ' . $fd['fillName']);
                    }
                    $this->seenFills[$key][$fd['fillName']] = true;
                    $this->fills[] = ['target' => $node['fillTarget'], 'name' => $fd['fillName'],
                        'nameOff' => $fd['fillNameOff'], 'node' => $node, 'inputs' => $fd['inputs']];
                }
                $this->collectBlocks($node['children']);
            } elseif ($node['kind'] === 'chain') {
                foreach ($node['branches'] as $b) {
                    $this->collectBlocks([$b]);
                }
            } elseif ($node['kind'] === 'text') {
                $this->collectBlocks($node['nodes']);
            }
        }
    }

    /** Whether a data-zt-render element's content counts as empty (§5.6): only
     *  whitespace, statement comments, snippets and fills. */
    private function contentIsEmpty(array $node): bool
    {
        foreach ($node['children'] as $c) {
            if (!$this->emptyContentNode($c)) {
                return false;
            }
        }
        return true;
    }

    private function emptyContentNode(array $c): bool
    {
        if ($c['kind'] === 'raw') {
            return $this->whitespaceBetween($c['start'], $c['end']);
        }
        if ($c['kind'] === 'text') {
            foreach ($c['nodes'] as $sub) {
                if (!$this->emptyContentNode($sub)) {
                    return false;
                }
            }
            return true;
        }
        if ($c['kind'] === 'statement' || $c['kind'] === 'assign') {
            return true;
        }
        if ($c['kind'] === 'element') {
            if ($c['fillDir'] !== null) {
                return true; // a fill's unit is removed from the content (§5.6)
            }
            $bd = $c['blockDir'];
            return $bd !== null && $bd['kind'] === 'snippet';
        }
        return false;
    }

    /** Whether the raw bytes at $j start the end tag </$lname (ws, / or > after). */
    private function isMatchingEndTag(int $j, string $lname): bool
    {
        if ($j + 1 >= $this->len || $this->s[$j] !== '<' || $this->s[$j + 1] !== '/') {
            return false;
        }
        $k = $j + 2;
        $nameStart = $k;
        while ($k < $this->len && !Scanner::ws($this->s[$k]) && $this->s[$k] !== '/' && $this->s[$k] !== '>') {
            $k++;
        }
        if ($k >= $this->len) {
            return false;
        }
        return strtolower(substr($this->s, $nameStart, $k - $nameStart)) === $lname;
    }

    /** Whether an element needs properly nested end tags even without directives
     *  (§5.2, §6.2): noscript, svg and math, and everything inside them. */
    private static function strictNesting(string $lname): bool
    {
        return $lname === 'noscript' || $lname === 'svg' || $lname === 'math';
    }

    private function buildElementNode(array $t, array $dirs, bool $isDirective, bool $isTemplate,
        array $children, ?array $endTag, array $innerDecls, ?array $forDir, ?array $htmlDir, int $contentEnd): array
    {
        if (!$isDirective) {
            // Ordinary element: check if any registered plugins apply (§9).
            $pluginNodes = $this->ordinaryStartTagNodes($t, $innerDecls);
            $nodes = $pluginNodes;
            foreach ($children as $c) {
                $nodes[] = $c;
            }
            if ($endTag !== null) {
                $nodes[] = $this->rawNode($endTag['start'], $endTag['end']);
            }
            return ['kind' => 'text', 'nodes' => $nodes, 'start' => $t['start'], 'end' => $contentEnd];
        }

        $condDir = null;
        $firstChainDir = null;
        foreach ($dirs as $d) {
            if (in_array($d['kind'], ['if', 'unless', 'elsif'], true) && $condDir === null) {
                $condDir = $d;
            }
            // The first elsif/else attribute (left to right) gives the element its
            // placement position (§5.2; review J2). An elsif that has nothing before
            // it to belong to is reported at the elsif, even if a later else on the
            // same tag is also invalid; a repeated else is reported at the first one.
            if (($d['kind'] === 'elsif' || $d['kind'] === 'else') && $firstChainDir === null) {
                $firstChainDir = $d;
            }
        }
        // The attribute that gives this element its branch identity (§3 position).
        $branchDir = $firstChainDir ?? $condDir ?? $forDir;
        $branchAttrOff = $branchDir !== null ? $branchDir['attr']['nameStart'] : $t['start'];

        $start = $t['start'];
        $end = $endTag !== null ? $endTag['end'] : $t['end'];
        [$uStart, $uEnd, $wholeLine] = $this->scanner->unit($start, $end);

        $startPlan = $this->buildStartPlan($t, $dirs, $innerDecls);

        $node = [
            'kind' => 'element', 'lname' => $t['lname'], 'isTemplate' => $isTemplate,
            'start' => $start, 'end' => $end, 'unitStart' => $uStart, 'unitEnd' => $uEnd,
            'wholeLine' => $wholeLine, 'dirs' => $dirs, 'hasFor' => $forDir !== null,
            // The branch identity is the first elsif/else attribute, matching
            // branchAttrOff (§5.2; review L2). An elsif+else element after a loop
            // is an elsif for placement, so "elsif can't follow a loop" is reported
            // at the elsif, earlier than the elsif+else combination at the else.
            // Such a combination is always a compile error, so this never changes
            // how a valid element renders.
            'condKind' => $firstChainDir !== null ? $firstChainDir['kind'] : ($condDir !== null ? $condDir['kind'] : null),
            'condExpr' => $condDir !== null ? $condDir['expr'] : null,
            'branchAttrOff' => $branchAttrOff,
            'forDir' => $forDir, 'htmlDir' => $htmlDir,
            'startPlan' => $startPlan, 'children' => $children,
            'endTag' => $endTag, 'void' => $t['void'],
            'contentStart' => $t['end'],
            'contentEnd' => $endTag !== null ? $endTag['start'] : $t['end'],
        ];
        if ($isTemplate) {
            $node['openTag'] = $t;
            $node['openUnit'] = $this->scanner->unit($t['start'], $t['end']);
            $node['closeUnit'] = $endTag !== null ? $this->scanner->unit($endTag['start'], $endTag['end']) : null;
        }
        return $node;
    }

    /**
     * Group sibling branch elements into chains (§5.2 Conditionals) and validate
     * elsif/else placement. Only whitespace may separate chain members; the gap
     * between their units is omitted from the output.
     */
    private function buildChains(array $nodes): array
    {
        $out = [];
        $i = 0;
        $count = count($nodes);
        while ($i < $count) {
            $node = $nodes[$i];
            $kind = $this->branchKind($node);
            if ($kind === 'elsif' || $kind === 'else') {
                // Not consumed by a preceding chain: an orphan branch (§5.2).
                $this->err('invalid-directive', $node['branchAttrOff'], 'elsif/else without a preceding branch');
                $out[] = $node;
                $i++;
                continue;
            }
            if ($kind === null) {
                $out[] = $node;
                $i++;
                continue;
            }
            // Start a chain with this if/unless/for element.
            $chain = [$node];
            $gaps = [];
            $j = $i + 1;
            $lastKind = $kind;
            $prev = $node;
            while ($j < $count) {
                // Collect whitespace-only nodes, then look for an elsif/else.
                $k = $j;
                $gapNodes = [];
                while ($k < $count && $this->isWhitespaceNode($nodes[$k])) {
                    $gapNodes[] = $nodes[$k];
                    $k++;
                }
                if ($k >= $count || $nodes[$k]['kind'] !== 'element') {
                    break;
                }
                $next = $nodes[$k];
                $nk = $this->branchKind($next);
                if ($nk !== 'elsif' && $nk !== 'else') {
                    break;
                }
                if (!$this->whitespaceBetween($prev['unitEnd'], $next['unitStart'])) {
                    break;
                }
                if (!$this->chainFollows($lastKind, $prev['hasFor'], $nk)) {
                    $this->err('invalid-directive', $next['branchAttrOff'], 'elsif/else in an invalid position');
                }
                foreach ($gapNodes as $g) {
                    $gaps[] = $g;
                }
                $chain[] = $next;
                $lastKind = $nk;
                $prev = $next;
                $j = $k + 1;
            }
            if (count($chain) === 1) {
                $out[] = $node;
                $i++;
                continue;
            }
            // Chain rule: if any branch's unit is [start,end), all use [start,end).
            $anyInline = false;
            foreach ($chain as $b) {
                if (!$b['wholeLine']) {
                    $anyInline = true;
                    break;
                }
            }
            if ($anyInline) {
                foreach ($chain as &$b) {
                    $b['unitStart'] = $b['start'];
                    $b['unitEnd'] = $b['end'];
                    $b['wholeLine'] = false;
                }
                unset($b);
            }
            $out[] = ['kind' => 'chain', 'branches' => $chain];
            foreach ($gaps as $g) {
                $out[] = $g; // covered by the chain span; emits nothing
            }
            $i = $j;
        }
        return $out;
    }

    /** Whether a node is whitespace-only text (§6), the gap between branches. */
    private function isWhitespaceNode(array $node): bool
    {
        if ($node['kind'] === 'raw') {
            return $this->whitespaceBetween($node['start'], $node['end']);
        }
        if ($node['kind'] === 'text') {
            foreach ($node['nodes'] as $sub) {
                if (!$this->isWhitespaceNode($sub)) {
                    return false;
                }
            }
            return true;
        }
        return false;
    }

    /** if/unless/elsif/else/for, or null. for counts only without if/unless. */
    private function branchKind(array $node): ?string
    {
        if ($node['kind'] !== 'element') {
            return null;
        }
        if ($node['condKind'] !== null) {
            return $node['condKind'];
        }
        if ($node['hasFor']) {
            return 'for';
        }
        return null;
    }

    /** Whether a branch of kind $next may follow a branch of kind $prev. */
    private function chainFollows(string $prev, bool $prevHasFor, string $next): bool
    {
        if ($next === 'elsif') {
            return ($prev === 'if' && !$prevHasFor) || $prev === 'elsif';
        }
        // else: after if (no for), elsif, or a pure for (branchKind 'for' means
        // the for carries no if/unless).
        return ($prev === 'if' && !$prevHasFor) || $prev === 'elsif' || $prev === 'for';
    }

    private function whitespaceBetween(int $a, int $b): bool
    {
        if ($b < $a) {
            return false;
        }
        for ($j = $a; $j < $b; $j++) {
            if (!Scanner::ws($this->s[$j])) {
                return false;
            }
        }
        return true;
    }

    /** The start tag of an element without directives: raw/interp/attrvalue nodes. */
    private function startTagNodes(array $t, array $decls): array
    {
        $spans = $this->attributeSpans($t, [], $decls);
        $nodes = [];
        $cursor = $t['start'];
        foreach ($t['attrs'] as $attr) {
            foreach ($this->valueNodes($t, $attr, $decls, $spans) as [$start, $end, $node]) {
                $this->addRaw($nodes, $cursor, $start);
                $nodes[] = $node;
                $cursor = $end;
            }
        }
        $this->addRaw($nodes, $cursor, $t['end']);
        return $nodes;
    }

    /** The {{ }} of one attribute value, from left to right. */
    private function attrInterps(array $t, array $attr): array
    {
        [$from, $to] = $attr['interps'] ?? [0, 0];
        $found = [];
        for ($i = $from; $i < $to; $i++) {
            if ($t['interps'][$i]['end'] <= $attr['valueEnd']) {
                $found[] = $t['interps'][$i];
            }
        }
        return $found;
    }

    /**
     * What is evaluated in one attribute value: a whole URL or CSS value, or each
     * {{ }} by itself.
     *
     * @return list<array{0: int, 1: int, 2: array}> start, end and node
     */
    private function valueNodes(array $t, array $attr, array $decls, array $spans): array
    {
        $span = $spans[$attr['nameStart']] ?? null;
        if ($span !== null) {
            return [[$span['start'], $span['end'], ['kind' => 'attrvalue', 'check' => $span['check'],
                'renderCheck' => $span['renderCheck'], 'parts' => $span['parts']]]];
        }
        $found = [];
        foreach ($this->attrInterps($t, $attr) as $interp) {
            $found[] = [$interp['start'], $interp['end'], $this->interpNode($interp, $decls)];
        }
        return $found;
    }

    /**
     * Build the start-tag plan for a directive element (§5.2). bind/class are
     * kept as render-time slots; control-flow and html directives are removed.
     * The Renderer assembles the plan because the data decides which bind/class
     * attributes are left and how they are spaced.
     */
    private function buildStartPlan(array $t, array $dirs, array $decls): array
    {
        $attrEnd = static fn(array $a): int => $a['hasEquals']
            ? ($a['quote'] !== '' ? $a['valueEnd'] + 1 : $a['valueEnd'])
            : $a['nameEnd'];
        $dirByStart = [];
        $removedIdx = [];
        foreach ($dirs as $d) {
            $dirByStart[$d['attr']['nameStart']] = $d;
            if (!in_array($d['kind'], ['bind', 'class'], true)) {
                $removedIdx[$d['attr']['nameStart']] = true;
            }
        }
        // Attribute escaping checks (§8.2–8.5) for the kept static attributes.
        $ri = [];
        foreach ($t['attrs'] as $i => $attr) {
            if (isset($removedIdx[$attr['nameStart']])) {
                $ri[$i] = true;
            }
        }
        $spans = $this->attributeSpans($t, $ri, $decls);

        $items = [];
        $prevEnd = $t['nameEnd'];
        $hasStaticClass = false;
        $present = [];
        foreach ($t['attrs'] as $attr) {
            $sep = [$prevEnd, $attr['nameStart']];
            $lower = strtolower($attr['name']);
            if (isset($dirByStart[$attr['nameStart']])) {
                $d = $dirByStart[$attr['nameStart']];
                if ($d['kind'] === 'bind') {
                    $tlower = strtolower($d['target']);
                    $present[$tlower] = true;
                    $items[] = ['sep' => $sep, 'kind' => 'bind', 'target' => $d['target'],
                        'lower' => $tlower, 'allowComplex' => isset($this->pluginOnSet[$tlower]),
                        'expr' => $d['expr'], 'exprOff' => $d['exprOff']];
                } elseif ($d['kind'] === 'class') {
                    $present['class'] = true;
                    $items[] = ['sep' => $sep, 'kind' => 'class', 'lower' => 'class',
                        'expr' => $d['expr'], 'exprOff' => $d['exprOff']];
                } else {
                    $items[] = ['sep' => $sep, 'kind' => 'removed', 'lower' => ''];
                }
            } else {
                if ($lower === 'class') {
                    $hasStaticClass = true;
                }
                $present[$lower] = true;
                $aEnd = $attrEnd($attr);
                $items[] = ['sep' => $sep, 'kind' => 'static', 'isClass' => $lower === 'class',
                    'name' => $attr['name'], 'lower' => $lower, 'hasEquals' => $attr['hasEquals'],
                    'nameStart' => $attr['nameStart'], 'valueStart' => $attr['valueStart'],
                    'valueEnd' => $attr['valueEnd'], 'attrEnd' => $aEnd,
                    'valueInterps' => $this->attrInterps($t, $attr),
                    'nodes' => $this->staticAttrNodes($t, $attr, $decls, $spans),
                    'valNodes' => $this->plugins !== [] && $attr['hasEquals']
                        ? $this->staticAttrValNodes($t, $attr, $decls, $spans) : []];
            }
            $prevEnd = $attrEnd($attr);
        }
        $plan = ['head' => [$t['start'], $t['nameEnd']], 'items' => $items,
            'tail' => [$prevEnd, $t['end']], 'hasStaticClass' => $hasStaticClass,
            'plugins' => []];

        if ($this->plugins !== [] && $t['lname'] !== 'template') {
            [$indices, $watched] = PluginRunner::relevant($present, $this->plugins);
            $this->checkPluginAttrs($t, $watched, true);
            if ($indices !== []) {
                $dynamicWatched = false;
                foreach ($plan['items'] as $it) {
                    if ($it['lower'] === '' || !isset($watched[$it['lower']])) {
                        continue;
                    }
                    if ($it['kind'] === 'bind' || $it['kind'] === 'class' || ($it['kind'] === 'static' && $it['valueInterps'] !== [])) {
                        $dynamicWatched = true;
                        break;
                    }
                }
                if (!$dynamicWatched) {
                    $plan['items'] = $this->compileStaticPlugins($t['lname'], $plan['items'], $indices, $watched);
                } else {
                    $plan['plugins'] = $indices;
                }
            }
        }
        return $plan;
    }

    /** Start-tag nodes for an ordinary element, running plugins when relevant (§9). */
    private function ordinaryStartTagNodes(array $t, array $decls): array
    {
        if ($this->plugins === []) {
            return $this->startTagNodes($t, $decls);
        }
        $present = [];
        foreach ($t['attrs'] as $attr) {
            $present[strtolower($attr['name'])] = true;
        }
        [$indices, $watched] = PluginRunner::relevant($present, $this->plugins);
        if ($indices === []) {
            return $this->startTagNodes($t, $decls);
        }
        $this->checkPluginAttrs($t, $watched, false);

        $spans = $this->attributeSpans($t, [], $decls);
        $attrEnd = static fn(array $a): int => $a['hasEquals']
            ? ($a['quote'] !== '' ? $a['valueEnd'] + 1 : $a['valueEnd'])
            : $a['nameEnd'];

        $items = [];
        $prevEnd = $t['nameEnd'];
        $dynamicWatched = false;
        $anyDynamic = false;
        foreach ($t['attrs'] as $attr) {
            $sep = [$prevEnd, $attr['nameStart']];
            $lower = strtolower($attr['name']);
            $aEnd = $attrEnd($attr);
            $interps = $this->attrInterps($t, $attr);
            if ($interps !== []) {
                $anyDynamic = true;
                if (isset($watched[$lower])) {
                    $dynamicWatched = true;
                }
            }
            $items[] = [
                'sep' => $sep, 'kind' => 'static', 'isClass' => false,
                'name' => $attr['name'], 'lower' => $lower, 'hasEquals' => $attr['hasEquals'],
                'nameStart' => $attr['nameStart'], 'valueStart' => $attr['valueStart'],
                'valueEnd' => $attr['valueEnd'], 'attrEnd' => $aEnd,
                'valueInterps' => $interps,
                'nodes' => $this->staticAttrNodes($t, $attr, $decls, $spans),
                'valNodes' => $attr['hasEquals'] ? $this->staticAttrValNodes($t, $attr, $decls, $spans) : [],
            ];
            $prevEnd = $aEnd;
        }

        $head = [$t['start'], $t['nameEnd']];
        $tail = [$prevEnd, $t['end']];
        $plan = ['head' => $head, 'items' => $items, 'tail' => $tail, 'hasStaticClass' => false, 'plugins' => []];
        if (!$dynamicWatched) {
            $plan['items'] = $this->compileStaticPlugins($t['lname'], $plan['items'], $indices, $watched);
            if (!$anyDynamic) {
                $assembled = [];
                foreach ($plan['items'] as $it) {
                    $gap = $it['sepText'] ?? substr($this->s, $it['sep'][0], $it['sep'][1] - $it['sep'][0]);
                    if ($it['kind'] === 'removed') {
                        $assembled[] = ['gap' => $gap, 'omitted' => true, 'text' => '', 'bare' => false];
                    } elseif ($it['kind'] === 'lit') {
                        $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => $it['text'], 'bare' => $it['bare']];
                    } elseif (!$it['hasEquals']) {
                        $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => $it['name'], 'bare' => true];
                    } else {
                        $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => substr($this->s, $it['nameStart'], $it['attrEnd'] - $it['nameStart']), 'bare' => false];
                    }
                }
                $html = PluginRunner::assembleTag(
                    substr($this->s, $head[0], $head[1] - $head[0]),
                    $assembled,
                    substr($this->s, $tail[0], $tail[1] - $tail[0]),
                );
                return [['kind' => 'lit', 'text' => $html]];
            }
        } else {
            $plan['plugins'] = $indices;
        }
        return [['kind' => 'starttag', 'lname' => $t['lname'], 'plan' => $plan]];
    }

    /** Run relevant plugins at compile time on static watched items (§9.5). */
    private function compileStaticPlugins(string $tagName, array $items, array $indices, array $watched): array
    {
        $in = [];
        foreach ($items as $i => $it) {
            $gap = $it['sepText'] ?? substr($this->s, $it['sep'][0], $it['sep'][1] - $it['sep'][0]);
            if ($it['kind'] === 'removed') {
                $in[] = ['gap' => $gap, 'name' => '', 'lower' => '', 'omitted' => true,
                    'text' => '', 'bare' => false, 'value' => null, 'changed' => false,
                    'fromPlugin' => false, 'origIndex' => $i];
            } elseif (isset($watched[$it['lower']])) {
                if (!$it['hasEquals']) {
                    $in[] = ['gap' => $gap, 'name' => $it['name'], 'lower' => $it['lower'], 'omitted' => false,
                        'text' => $it['name'], 'bare' => true, 'value' => true, 'changed' => false,
                        'fromPlugin' => false, 'origIndex' => $i];
                } else {
                    $raw = substr($this->s, $it['valueStart'], $it['valueEnd'] - $it['valueStart']);
                    $text = substr($this->s, $it['nameStart'], $it['attrEnd'] - $it['nameStart']);
                    $in[] = ['gap' => $gap, 'name' => $it['name'], 'lower' => $it['lower'], 'omitted' => false,
                        'text' => $text, 'bare' => false, 'value' => References::decodeText($raw), 'changed' => false,
                        'fromPlugin' => false, 'origIndex' => $i];
                }
            } else {
                // Unwatched attribute: keep slot intact (invisible to plugins).
                $in[] = ['gap' => $gap, 'name' => $it['name'] ?? '', 'lower' => '', 'omitted' => false,
                    'text' => "\0", 'bare' => false, 'value' => null, 'changed' => false,
                    'fromPlugin' => false, 'origIndex' => $i];
            }
        }

        $out = PluginRunner::apply($tagName, $in, $this->plugins, $indices);
        $result = [];
        foreach ($out as $ra) {
            if ($ra['omitted']) {
                if ($ra['origIndex'] >= 0) {
                    $orig = $items[$ra['origIndex']];
                    $result[] = ['kind' => 'removed', 'sep' => $orig['sep'] ?? null,
                        'sepText' => $orig['sepText'] ?? null, 'lower' => ''];
                } else {
                    $result[] = ['kind' => 'removed', 'sep' => null,
                        'sepText' => $ra['gap'], 'lower' => ''];
                }
            } elseif ($ra['fromPlugin']) {
                $result[] = ['kind' => 'lit', 'sepText' => $ra['gap'], 'text' => $ra['text'],
                    'bare' => $ra['bare'], 'lower' => $ra['lower']];
            } elseif ($ra['changed']) {
                $orig = $items[$ra['origIndex']];
                $result[] = ['kind' => 'lit', 'sep' => $orig['sep'] ?? null,
                    'sepText' => $orig['sepText'] ?? null, 'text' => $ra['text'],
                    'bare' => $ra['bare'], 'lower' => $ra['lower']];
            } else {
                $result[] = $items[$ra['origIndex']];
            }
        }
        return $result;
    }

    /** Check duplicate plugin trigger attributes (§9.2) and unsupported character
     *  references in watched static attributes (§9.3). */
    private function checkPluginAttrs(array $t, array $watched, bool $skipDirectives): void
    {
        $seenOn = [];
        foreach ($t['attrs'] as $attr) {
            $lower = strtolower($attr['name']);
            if ($skipDirectives && str_starts_with($lower, 'data-zt-')) {
                continue;
            }
            if (isset($this->pluginOnSet[$lower])) {
                if (isset($seenOn[$lower])) {
                    $this->err('invalid-directive', $attr['nameStart'], 'duplicate plugin trigger attribute: ' . $attr['name']);
                } else {
                    $seenOn[$lower] = true;
                }
            }
            if (isset($watched[$lower]) && $attr['hasEquals'] && $attr['valueStart'] < $attr['valueEnd']) {
                $cursor = $attr['valueStart'];
                $ve = $attr['valueEnd'];
                $segments = [];
                foreach ($this->attrInterps($t, $attr) as $interp) {
                    if ($interp['start'] > $cursor) {
                        $segments[] = [$cursor, $interp['start']];
                    }
                    $cursor = $interp['end'];
                }
                if ($cursor < $ve) {
                    $segments[] = [$cursor, $ve];
                }
                foreach ($segments as [$segStart, $segEnd]) {
                    $i = $segStart;
                    while ($i < $segEnd) {
                        [, $off, $unsupported, $next] = References::at($this->s, $i, $segEnd);
                        if ($unsupported) {
                            $this->err('syntax-error', $off, 'unsupported character reference in plugin attribute');
                            break 2;
                        }
                        $i = $next;
                    }
                }
            }
        }
    }

    /** Only the nodes inside an attribute's value (for plugin decoding). */
    private function staticAttrValNodes(array $t, array $attr, array $decls, array $spans): array
    {
        $nodes = [];
        $cursor = $attr['valueStart'];
        foreach ($this->valueNodes($t, $attr, $decls, $spans) as [$start, $end, $node]) {
            $this->addRaw($nodes, $cursor, $start);
            $nodes[] = $node;
            $cursor = $end;
        }
        $this->addRaw($nodes, $cursor, $attr['valueEnd']);
        return $nodes;
    }

    /** The nodes of one kept static attribute (raw bytes, {{ }}, URL/CSS spans). */
    private function staticAttrNodes(array $t, array $attr, array $decls, array $spans): array
    {
        $nodes = [];
        $cursor = $attr['nameStart'];
        foreach ($this->valueNodes($t, $attr, $decls, $spans) as [$start, $end, $node]) {
            $this->addRaw($nodes, $cursor, $start);
            $nodes[] = $node;
            $cursor = $end;
        }
        $this->addRaw($nodes, $cursor, $attr['hasEquals']
            ? ($attr['quote'] !== '' ? $attr['valueEnd'] + 1 : $attr['valueEnd']) : $attr['nameEnd']);
        return $nodes;
    }

    /**
     * Attribute-value spans (URL/CSS) for kept attributes (§8.2–8.4).
     *
     * @return array<int, array> by the offset of the attribute's name
     */
    private function attributeSpans(array $t, array $removedIdx, array $decls): array
    {
        $spans = [];
        foreach ($t['attrs'] as $i => $attr) {
            if (isset($removedIdx[$i]) || !$attr['hasEquals'] || $attr['quote'] === '') {
                continue;
            }
            $lower = strtolower($attr['name']);
            if (str_starts_with($lower, 'data-zt-')) {
                continue;
            }
            $vs = $attr['valueStart'];
            $ve = $attr['valueEnd'];
            $attrInterps = $this->attrInterps($t, $attr);
            if ($attrInterps === []) {
                continue;
            }
            $check = AttributeCheck::classify($attr['name'], $t['lname']);
            if ($check === 'js') {
                foreach (JsCheck::check($this->src, $vs, $ve, $attrInterps) as $e) {
                    $this->errors[] = $e;
                }
                continue;
            }
            if ($check === 'srcdoc' || $check === 'animate') {
                $this->err('invalid-interpolation', $attrInterps[0]['start'], '{{ }} not allowed in ' . $attr['name']);
                continue;
            }
            if ($check === 'url') {
                $first = $attrInterps[0];
                $prefix = substr($this->s, $vs, $first['start'] - $vs);
                $amps = [];
                for ($k = 0; $k < strlen($prefix); $k++) {
                    if ($prefix[$k] === '&') {
                        $amps[$k] = true;
                    }
                }
                $result = AttributeCheck::detectScheme($prefix, $amps);
                if (AttributeCheck::prefixInvalid($result)) {
                    $this->err('invalid-interpolation', $first['start'], 'javascript or unclear URL scheme before {{ }}');
                    continue;
                }
                $spans[$attr['nameStart']] = ['start' => $vs, 'end' => $ve, 'check' => 'url',
                    'renderCheck' => AttributeCheck::prefixNeedsRenderCheck($result),
                    'parts' => $this->spanParts($vs, $ve, $attrInterps, $decls)];
            } elseif ($check === 'css') {
                $spans[$attr['nameStart']] = ['start' => $vs, 'end' => $ve, 'check' => 'css', 'renderCheck' => false,
                    'parts' => $this->spanParts($vs, $ve, $attrInterps, $decls)];
            }
        }
        return $spans;
    }

    private function spanParts(int $vs, int $ve, array $interps, array $decls): array
    {
        $parts = [];
        $cursor = $vs;
        foreach ($interps as $interp) {
            if ($interp['start'] > $cursor) {
                $parts[] = ['kind' => 'raw', 'start' => $cursor, 'end' => $interp['start']];
            }
            $parts[] = $this->interpNode($interp, $decls);
            $cursor = $interp['end'];
        }
        if ($cursor < $ve) {
            $parts[] = ['kind' => 'raw', 'start' => $cursor, 'end' => $ve];
        }
        return $parts;
    }

    /** Add raw bytes (unit coverage is subtracted later by applyCoverage). */
    private function addRaw(array &$nodes, int $a, int $b): void
    {
        if ($a < $b) {
            $nodes[] = ['kind' => 'raw', 'start' => $a, 'end' => $b];
        }
    }

    /**
     * Subtract unit coverage from raw text so bytes belonging to a directive
     * element's unit (leading whitespace / trailing newline) are not also
     * emitted as surrounding text (§5.2 Whitespace). Coverage is local to each
     * sibling list: statement-comment units plus the units of direct directive
     * element / chain members. $covered has the ranges from outside that overlap
     * the list, and only those: passing all of them down made this quadratic.
     */
    private function applyCoverage(array &$nodes, array $covered): void
    {
        foreach ($nodes as $node) {
            if ($node['kind'] === 'element') {
                $covered[] = [$node['unitStart'], $node['unitEnd']];
            } elseif ($node['kind'] === 'chain') {
                $b = $node['branches'];
                $covered[] = [$b[0]['unitStart'], $b[count($b) - 1]['unitEnd']];
            }
        }
        usort($covered, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $reach = self::reach($covered);

        $new = [];
        // Raw nodes appear in document order, so a single pointer advances through
        // the sorted coverage instead of re-scanning it from the start for every
        // raw node (which was O(n^2) over many siblings; review K).
        $ci = 0;
        $m = count($covered);
        foreach ($nodes as $node) {
            if ($node['kind'] === 'raw') {
                $cur = $node['start'];
                $end = $node['end'];
                while ($ci < $m && $covered[$ci][1] <= $cur) {
                    $ci++;
                }
                for ($k = $ci; $k < $m; $k++) {
                    [$cs, $ce] = $covered[$k];
                    if ($cs >= $end) {
                        break;
                    }
                    if ($ce <= $cur) {
                        continue;
                    }
                    if ($cs > $cur) {
                        $new[] = ['kind' => 'raw', 'start' => $cur, 'end' => $cs];
                    }
                    $cur = max($cur, $ce);
                    if ($cur >= $end) {
                        break;
                    }
                }
                if ($cur < $end) {
                    $new[] = ['kind' => 'raw', 'start' => $cur, 'end' => $end];
                }
            } else {
                $new[] = $node;
            }
        }
        $nodes = $new;

        foreach ($nodes as &$node) {
            if ($node['kind'] === 'element') {
                $this->applyCoverage($node['children'], $this->contentCoverage($node));
            } elseif ($node['kind'] === 'chain') {
                foreach ($node['branches'] as &$b) {
                    $this->applyCoverage($b['children'], $this->contentCoverage($b));
                }
                unset($b);
            } elseif ($node['kind'] === 'text') {
                // A text token with interpolations keeps its raw parts nested;
                // sibling directive units must clip them too (§5.2 Whitespace).
                $this->applyCoverage($node['nodes'], self::overlapping($covered, $reach, $node['start'], $node['end']));
            }
        }
        unset($node);
    }

    /** What clips the content of a directive element from outside its children. */
    private function contentCoverage(array $node): array
    {
        $covered = self::overlapping($this->removed, $this->removedReach, $node['contentStart'], $node['contentEnd']);
        if ($node['isTemplate']) {
            // The opening/closing tag units clip the unwrapped content.
            $covered[] = $node['openUnit'];
            if ($node['closeUnit'] !== null) {
                $covered[] = $node['closeUnit'];
            }
        }
        return $covered;
    }

    /** For each range, the furthest end so far. It only grows, so overlapping() can
     *  search in it, also if some ranges are inside others. */
    private static function reach(array $ranges): array
    {
        $reach = [];
        $end = 0;
        foreach ($ranges as $range) {
            $reach[] = $end = max($end, $range[1]);
        }
        return $reach;
    }

    /** The ranges, sorted by their start, that overlap [$from, $to). */
    private static function overlapping(array $ranges, array $reach, int $from, int $to): array
    {
        $lo = 0;
        $hi = $n = count($ranges);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($reach[$mid] > $from) {
                $hi = $mid;
            } else {
                $lo = $mid + 1;
            }
        }
        $found = [];
        for (; $lo < $n && $ranges[$lo][0] < $to; $lo++) {
            if ($ranges[$lo][1] > $from) {
                $found[] = $ranges[$lo];
            }
        }
        return $found;
    }

    private function rawNode(int $a, int $b): array
    {
        $nodes = [];
        $this->addRaw($nodes, $a, $b);
        if (count($nodes) === 1) {
            return $nodes[0];
        }
        return ['kind' => 'text', 'nodes' => $nodes, 'start' => $a, 'end' => $b];
    }

    /** A text/comment/declaration token. */
    private function nonElement(int &$pos, array &$decls): array
    {
        $t = $this->tokens[$pos];
        $pos++;
        if ($t['kind'] === 'comment') {
            if ($t['statement']) {
                return $this->statementNode($t, $decls);
            }
            return $this->rawNode($t['start'], $t['end']);
        }
        if ($t['kind'] === 'decl') {
            return $this->rawNode($t['start'], $t['end']);
        }
        $nodes = [];
        foreach ($t['parts'] as $part) {
            if ($part['kind'] === 'raw') {
                $this->addRaw($nodes, $part['start'], $part['end']);
            } else {
                $nodes[] = $this->interpNode($part, $decls);
            }
        }
        if (count($nodes) === 1) {
            return $nodes[0];
        }
        return ['kind' => 'text', 'nodes' => $nodes, 'start' => $t['start'], 'end' => $t['end']];
    }

    /**
     * A statement comment node (§5.3). @assign declares a name from after the
     * statement until the end of the innermost directive element (structural: the
     * group is added to this scope's running declarations). @props was parsed in
     * the constructor. Both output nothing but end a sibling chain (§5.2).
     */
    private function statementNode(array $t, array &$decls): array
    {
        if ($t['stmt'] === 'layout') {
            // @layout (§5.3): a string target and arguments seeing the names
            // declared before it. Everything after it is the layout's slot content.
            [$chars, $offs] = $this->rawChars($t['stmtContentStart'], $t['stmtContentEnd']);
            $r = Blocks::parseLayout($chars, $offs, $t['stmtContentEnd'], $decls, -1, $this->appKeys, $this->hostFilters);
            foreach ($r['errors'] as $e) {
                $this->errors[] = $e;
            }
            $this->layoutSeen = true;
            if ($this->layout === null && $r['target'] !== null) {
                $this->layoutDecls = $decls; // what layout fills see (§5.6)
                $this->layout = ['target' => $r['target'], 'targetOff' => $r['targetOff'],
                    'inputs' => $r['inputs'], 'atOffset' => $t['atOffset']];
                return ['kind' => 'layout', 'layout' => $this->layout];
            }
            return ['kind' => 'statement'];
        }
        if ($t['stmt'] === 'assign') {
            [$chars, $offs] = $this->rawChars($t['stmtContentStart'], $t['stmtContentEnd']);
            // The expression does not see the name being assigned (§5.3).
            $expr = new Expr($chars, $offs, $t['stmtContentEnd'], $decls, -1, $this->appKeys, $this->hostFilters);
            $r = $expr->parseAssign();
            foreach ($r['errors'] as $e) {
                $this->errors[] = $e;
            }
            if ($r['name'] !== null) {
                Expr::declare($decls, [$r['name']], $t['end']);
                return ['kind' => 'assign', 'name' => $r['name'], 'expr' => $r['expr'], 'off' => $t['atOffset']];
            }
        }
        return ['kind' => 'statement'];
    }

    /**
     * Report the earliest unclosed directive, noscript, svg or math element at EOF
     * (§5.2). All open elements are tracked, not only those: an end tag closes the
     * innermost open element with its name, so a non-directive element opened
     * inside a directive element can consume the end tag the directive needs.
     */
    private function eofCheck(): void
    {
        if ($this->mismatch || $this->badSelfClose) {
            return;
        }
        // When the file breaks off, still report an unclosed directive element if
        // every construct was readable (the break is a text/interpolation error).
        // If it breaks off inside a tag, comment, declaration or special element,
        // that break-off error stands instead (§3, §5.2; review H2).
        if ($this->aborted && $this->breakOff) {
            return;
        }
        foreach ($this->open as $k) {
            $t = $this->tokens[$k];
            if ($this->isDirectiveToken($t) || self::strictNesting($t['lname'])) {
                $this->err('syntax-error', $t['start'], 'unclosed directive element');
                return;
            }
        }
    }

    /** Whether a start token carries at least one known directive (§5.2). */
    private function isDirectiveToken(array $t): bool
    {
        foreach ($t['attrs'] as $attr) {
            $lower = strtolower($attr['name']);
            if (str_starts_with($lower, 'data-zt-bind:')) {
                return true;
            }
            if (in_array($lower, ['data-zt-if', 'data-zt-elsif', 'data-zt-else', 'data-zt-unless',
                'data-zt-for', 'data-zt-class', 'data-zt-html', 'data-zt-fragment', 'data-zt-snippet',
                'data-zt-render', 'data-zt-slot', 'data-zt-fill', 'data-zt-json', 'data-zt-json-merge',
                'data-zt-once', 'data-zt-push', 'data-zt-stack'], true)) {
                return true;
            }
        }
        return false;
    }
}