<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Rendering: walks the compiled tree (§5.2) with data and a mode (§4.6) and
 * writes output. No data is stored in the compiled template; each render gets
 * its own scope. The first render error reached is reported (§3).
 */
final class Renderer
{
    private Source $src;
    /** @var array the file currently being rendered (its blocks resolve local targets). */
    private array $currentFile;
    /** Number of data-zt-render/@layout calls running inside each other (§5.6). */
    private int $depth = 0;
    /** data-zt-once keys already rendered in this host render (§5.7). Fresh per
     *  render: a new Renderer is made for each render of a template or block. */
    private array $onceUsed = [];
    /** data-zt-push content collected per stack name in this render (§5.7). */
    private array $stackContent = [];
    /** Stack names in the order they first got non-empty content (left-over order). */
    private array $stackOrder = [];
    /** @var array<string,true> */
    private array $stackFirstNonEmpty = [];
    /** Stack names a rendered data-zt-stack has claimed (first rendered wins). */
    private array $stackClaimed = [];
    /** Number of data-zt-push bodies being rendered; a stack inside one is an error. */
    private int $pushDepth = 0;
    /** Unique per-render marker wrapping a stack placeholder in the output. */
    private string $stackNonce;
    /** The caller of the block/file being rendered: its fills, content and scope
     *  (§5.6 Slots). Null for a host render or an in-place fragment. */
    private ?array $caller = null;

    public function __construct(
        private readonly array $files,
        private readonly string $entryKey,
        private readonly string $mode,
        private readonly ZtmlMap $app,
        private readonly array $plugins = [],
        private readonly array $hostFilters = [],
    ) {
        $this->src = $this->files[$this->entryKey]['src'];
        $this->currentFile = $this->files[$this->entryKey];
        // A 128-bit random nonce makes a stack placeholder collide with template
        // text or data effectively never; it is replaced after the whole render.
        $this->stackNonce = "\x00\x01ztml-stack\x02" . bin2hex(random_bytes(16)) . "\x03";
    }

    /** Render a whole file with data as its @props inputs (§5.3). */
    public function renderFile(array $fd, ZtmlMap $data): string
    {
        $this->src = $fd['src'];
        $this->currentFile = $fd;
        $scope = [];
        if ($fd['props'] !== null) {
            // Inputs are resolved in order (§5.3): a supplied value (even nil) is
            // used; otherwise the default is evaluated, seeing $app and the names
            // resolved before it; otherwise the input is missing.
            foreach ($fd['props']['decls'] as $d) {
                $name = $d['name'];
                if ($data->has($name)) {
                    $scope[$name] = $data->get($name);
                } elseif ($d['default'] !== null) {
                    $scope[$name] = $this->eval($d['default'], $scope);
                }
            }
        }
        return $this->renderNodes($fd['ast'], $scope);
    }

    /**
     * Render one fragment/snippet of a file from the host (§5.6). The data supplies
     * the inputs; a fragment input has no default (missing when not supplied), a
     * snippet input uses its default. Nothing outside the block is evaluated.
     */
    public function renderHostBlock(string $path, string $name, ZtmlMap $data): string
    {
        $fd = $this->files[$path];
        $this->src = $fd['src'];
        $this->currentFile = $fd;
        if (!isset($fd['blocks'][$name])) {
            throw new \InvalidArgumentException('no such block: ' . $name);
        }
        $block = $fd['blocks'][$name];
        $scope = [];
        foreach ($block['inputs'] as $in) {
            if ($data->has($in['name'])) {
                $scope[$in['name']] = $data->get($in['name']);
            } elseif ($block['kind'] === 'snippet' && $in['expr'] !== null) {
                $scope[$in['name']] = $this->eval($in['expr'], $scope);
            }
        }
        return $this->elementUnit($block['node'], $scope);
    }

    /** Render a whole file with already-evaluated input values (data-zt-render). */
    private function renderFileWithInputs(array $fd, array $inputVals): string
    {
        $scope = [];
        if ($fd['props'] !== null) {
            foreach ($fd['props']['decls'] as $d) {
                $name = $d['name'];
                if (array_key_exists($name, $inputVals)) {
                    $scope[$name] = $inputVals[$name];
                } elseif ($d['default'] !== null) {
                    $scope[$name] = $this->eval($d['default'], $scope);
                }
            }
        }
        return $this->renderNodes($fd['ast'], $scope);
    }

    /** Resolve a block's inputs from passed values, applying snippet defaults. */
    private function resolveBlockInputs(array $block, array $inputVals): array
    {
        $scope = [];
        foreach ($block['inputs'] as $in) {
            if (array_key_exists($in['name'], $inputVals)) {
                $scope[$in['name']] = $inputVals[$in['name']];
            } elseif ($block['kind'] === 'snippet' && $in['expr'] !== null) {
                $scope[$in['name']] = $this->eval($in['expr'], $scope);
            }
        }
        return $scope;
    }

    /**
     * Render a data-zt-render target (§5.6): check the depth before the inputs,
     * evaluate the inputs in the caller scope, then render the target block or
     * file with only those inputs and $app. The output is placed as raw HTML.
     */
    private function renderTarget(array $node, array $scope): string
    {
        $rd = $node['renderDir'];
        // At most 100 renders may run inside each other; one more is a
        // limit-exceeded at its target, before its inputs are evaluated (§5.6).
        if ($this->depth >= 100) {
            throw $this->src->error('limit-exceeded', $rd['targetOff'], 'too many nested block renders');
        }
        $inputVals = [];
        foreach ($rd['inputs'] as $in) {
            $inputVals[$in['name']] = $this->eval($in['expr'], $scope);
        }
        $caller = [
            'fills' => $this->currentFile['fillsByTarget'][(string) $node['start']] ?? [],
            'content' => $node['children'],
            'scope' => $scope,
            'file' => $this->currentFile,
            'outer' => $this->caller,
        ];
        return $this->renderWithCaller($rd['target'], $inputVals, $caller);
    }

    /**
     * Render a whole file's @layout (§5.3): the rest of the file is the content for
     * the layout's slots. The layout sees only its arguments and $app.
     */
    private function renderLayout(array $node, array $content, array $scope): string
    {
        $layout = $node['layout'];
        if ($this->depth >= 100) {
            throw $this->src->error('limit-exceeded', $layout['targetOff'], 'too many nested block renders');
        }
        $inputVals = [];
        foreach ($layout['inputs'] as $in) {
            $inputVals[$in['name']] = $this->eval($in['expr'], $scope);
        }
        $caller = [
            'fills' => $this->currentFile['fillsByTarget']['layout'] ?? [],
            'content' => $content,
            'scope' => $scope,
            'file' => $this->currentFile,
            'outer' => $this->caller,
        ];
        return $this->renderWithCaller($layout['target'], $inputVals, $caller);
    }

    /**
     * Resolve a target and render it with the given inputs and caller (§5.6). The
     * caller's fills/content fill the target's slots; they are rendered in the
     * caller's own scope/file, with the caller's caller active for their slots.
     */
    private function renderWithCaller(array $target, array $inputVals, array $caller): string
    {
        if ($target['kind'] === 'local') {
            $file = $this->currentFile;
            $block = $file['blocks'][$target['name']];
        } else {
            $file = $this->files[$target['path']];
            $block = $target['block'] !== null ? $file['blocks'][$target['block']] : null;
        }
        $prevSrc = $this->src;
        $prevFile = $this->currentFile;
        $prevCaller = $this->caller;
        $this->src = $file['src'];
        $this->currentFile = $file;
        $this->caller = $caller;
        $this->depth++;
        try {
            if ($block !== null) {
                $blockScope = $this->resolveBlockInputs($block, $inputVals);
                return $this->elementUnit($block['node'], $blockScope);
            }
            return $this->renderFileWithInputs($file, $inputVals);
        } finally {
            $this->depth--;
            $this->src = $prevSrc;
            $this->currentFile = $prevFile;
            $this->caller = $prevCaller;
        }
    }

    /**
     * The content of a slot element (§5.6): the fill supplied by the caller, or the
     * fallback (the element's own content) when not filled. Slot values are
     * evaluated only when filled, all of them left to right; the fallback renders
     * without evaluating them.
     */
    private function renderSlotContent(array $node, array $scope): string
    {
        $sd = $node['slotDir'];
        $caller = $this->caller;
        $name = $sd['slotName'];
        $fill = null;
        $isContent = false;
        if ($caller !== null) {
            if ($name === null) {
                if ($caller['content'] !== null && !$this->contentNodesEmpty($caller['content'], $caller['file']['src'])) {
                    $isContent = true;
                }
            } elseif (isset($caller['fills'][$name])) {
                $fill = $caller['fills'][$name];
            }
        }
        if ($fill === null && !$isContent) {
            return $this->renderNodes($node['children'], $scope); // fallback
        }
        $slotVals = [];
        foreach ($sd['inputs'] as $in) {
            $slotVals[$in['name']] = $this->eval($in['expr'], $scope);
        }
        if ($isContent) {
            return $this->renderCallerNodes($caller['content'], $caller['scope'], $caller);
        }
        $fillScope = $caller['scope'];
        foreach ($fill['inputs'] as $in) {
            $fillScope[$in['name']] = $slotVals[$in['name']];
        }
        return $this->renderCallerFill($fill['node'], $fillScope, $caller);
    }

    /** Render caller-supplied content nodes in the caller's scope/file (§5.6). */
    private function renderCallerNodes(array $nodes, array $scope, array $caller): string
    {
        $prevSrc = $this->src;
        $prevFile = $this->currentFile;
        $prevCaller = $this->caller;
        $this->src = $caller['file']['src'];
        $this->currentFile = $caller['file'];
        $this->caller = $caller['outer'];
        try {
            return $this->renderNodes($nodes, $scope);
        } finally {
            $this->src = $prevSrc;
            $this->currentFile = $prevFile;
            $this->caller = $prevCaller;
        }
    }

    /** Render a fill element for a slot, in the caller's scope/file (§5.6). */
    private function renderCallerFill(array $fillNode, array $fillScope, array $caller): string
    {
        $prevSrc = $this->src;
        $prevFile = $this->currentFile;
        $prevCaller = $this->caller;
        $this->src = $caller['file']['src'];
        $this->currentFile = $caller['file'];
        $this->caller = $caller['outer'];
        try {
            return $this->elementUnit($fillNode, $fillScope);
        } finally {
            $this->src = $prevSrc;
            $this->currentFile = $prevFile;
            $this->caller = $prevCaller;
        }
    }

    /** Whether content nodes count as empty (§5.6): only whitespace, statement
     *  comments, snippets and fills. */
    private function contentNodesEmpty(array $nodes, Source $src): bool
    {
        foreach ($nodes as $c) {
            if (!$this->emptyContentNode($c, $src)) {
                return false;
            }
        }
        return true;
    }

    private function emptyContentNode(array $c, Source $src): bool
    {
        if ($c['kind'] === 'raw') {
            for ($j = $c['start']; $j < $c['end']; $j++) {
                if (!Scanner::ws($src->text[$j])) {
                    return false;
                }
            }
            return true;
        }
        if ($c['kind'] === 'text') {
            return $this->contentNodesEmpty($c['nodes'], $src);
        }
        if ($c['kind'] === 'statement' || $c['kind'] === 'assign' || $c['kind'] === 'layout') {
            return true;
        }
        if ($c['kind'] === 'element') {
            if ($c['fillDir'] !== null) {
                return true;
            }
            $bd = $c['blockDir'];
            return $bd !== null && $bd['kind'] === 'snippet';
        }
        return false;
    }

    private function renderNodes(array $nodes, array &$scope): string
    {
        $out = '';
        $count = count($nodes);
        for ($i = 0; $i < $count; $i++) {
            $node = $nodes[$i];
            if ($node['kind'] === 'assign') {
                // @assign evaluates where it stands and stores the value for the
                // rest of this scope (§5.3). Ordinary elements share this scope;
                // directive elements render their content in their own.
                $scope[$node['name']] = $this->eval($node['expr'], $scope);
                continue;
            }
            if ($node['kind'] === 'statement') {
                continue; // a statement comment outputs nothing
            }
            if ($node['kind'] === 'layout') {
                // @layout wraps the rest of the file, which is its slot content
                // (§5.3). Only whitespace/statements may precede it, and the
                // whitespace before it isn't output, so drop what came before.
                $content = array_slice($nodes, $i + 1);
                return $this->renderLayout($node, $content, $scope);
            }
            if ($node['kind'] === 'text') {
                // Inline: an ordinary element's content shares the running scope,
                // so an @assign inside it leaks out (§5.3).
                $out .= $this->renderNodes($node['nodes'], $scope);
                continue;
            }
            $out .= $this->renderNode($node, $scope);
        }
        return $out;
    }

    private function renderNode(array $node, array $scope): string
    {
        switch ($node['kind']) {
            case 'raw':
                return substr($this->src->text, $node['start'], $node['end'] - $node['start']);
            case 'lit':
                return $node['text'];
            case 'starttag':
                return $this->renderStartPlan($node['plan'], $node['lname'], $scope);
            case 'interp':
                return $this->output($this->eval($node['node'], $scope), $node);
            case 'attrvalue':
                return $this->renderAttrValue($node, $scope);
            case 'element':
                return $this->renderElement($node, $scope);
            case 'chain':
                return $this->renderChain($node, $scope);
        }
        throw new \RuntimeException('unknown node kind: ' . $node['kind']);
    }

    private function rawBytes(int $a, int $b): string
    {
        return substr($this->src->text, $a, $b - $a);
    }

    /** Render a conditional chain (§5.2): first truthy branch, else the else. */
    private function renderChain(array $node, array $scope): string
    {
        foreach ($node['branches'] as $b) {
            if ($b['condKind'] === 'else') {
                return $this->renderBranch($b, $scope); // fallback
            }
            if ($b['hasFor']) {
                // for … else: the else renders only when L == 0, not when the
                // loop ran but printed nothing (§5.2 Loops).
                $result = $this->renderFor($b, $scope);
                if ($result['L'] > 0) {
                    return $result['out'];
                }
                continue;
            }
            $cond = $this->eval($b['condExpr'], $scope);
            $take = $b['condKind'] === 'unless' ? !Value::truthy($cond) : Value::truthy($cond);
            if ($take) {
                return $this->renderElementBody($b, $scope);
            }
        }
        return '';
    }

    /** Render one branch element: for loop, then condition, then the element. */
    private function renderBranch(array $node, array $scope): string
    {
        if ($node['hasFor']) {
            return $this->renderFor($node, $scope)['out'];
        }
        if ($node['condKind'] === 'if' || $node['condKind'] === 'unless' || $node['condKind'] === 'elsif') {
            $cond = $this->eval($node['condExpr'], $scope);
            $take = $node['condKind'] === 'unless' ? !Value::truthy($cond) : Value::truthy($cond);
            if (!$take) {
                return '';
            }
        }
        return $this->renderElementBody($node, $scope);
    }

    /**
     * The for loop (§5.2 Loops). Returns the rendered units and L, the length
     * of the selected slice; a following else depends on L, not on the output.
     *
     * @return array{out: string, L: int}
     */
    private function renderFor(array $node, array $scope): array
    {
        $clause = $node['forDir']['clause'];
        $coll = $this->eval($clause['collection'], $scope);
        $items = $this->sequence($coll, $clause['collOff']);
        // limit/offset left to right as written, in the enclosing scope.
        $limit = null;
        $offset = 0;
        foreach ($clause['params'] as $p) {
            $v = $this->eval($p['expr'], $scope);
            if (!is_float($v) || !Number::isSafeInteger($v)) {
                throw $this->src->error('type-error', $p['off'], 'for ' . $p['kind'] . ' must be a safe integer');
            }
            if ($v < 0) {
                throw $this->src->error('value-error', $p['off'], 'for ' . $p['kind'] . ' must be non-negative');
            }
            if ($p['kind'] === 'limit') {
                $limit = (int) $v;
            } else {
                $offset = (int) $v;
            }
        }
        $n = count($items);
        $items = array_slice($items, min($n, $offset));
        if ($limit !== null) {
            $items = array_slice($items, 0, min(count($items), $limit));
        }
        if ($clause['reversed']) {
            $items = array_reverse($items);
        }
        $L = count($items);
        if ($L === 0) {
            return ['out' => '', 'L' => 0]; // a following else sibling is rendered by the chain
        }
        $out = '';
        for ($i = 0; $i < $L; $i++) {
            $forloop = new ZtmlMap([
                ['index', (float) ($i + 1)],
                ['index0', (float) $i],
                ['first', $i === 0],
                ['last', $i === $L - 1],
                ['length', (float) $L],
            ]);
            $iterScope = $scope;
            $iterScope[$clause['var']] = $items[$i];
            $iterScope['forloop'] = $forloop;
            if ($node['condKind'] === 'if' || $node['condKind'] === 'unless') {
                $cond = $this->eval($node['condExpr'], $iterScope);
                $take = $node['condKind'] === 'unless' ? !Value::truthy($cond) : Value::truthy($cond);
                if (!$take) {
                    continue;
                }
            }
            $out .= $this->renderElementBody($node, $iterScope);
        }
        return ['out' => $out, 'L' => $L];
    }

    /** The sequence a for collection evaluates to (§5.2). */
    private function sequence(mixed $coll, int $off): array
    {
        if ($coll instanceof ZtmlList) {
            return $coll->items;
        }
        if ($coll instanceof ZtmlMap) {
            $items = [];
            foreach ($coll->entries() as [$key, $value]) {
                $items[] = new ZtmlList([$key, $value]);
            }
            return $items;
        }
        if ($coll === null) {
            return [];
        }
        throw $this->src->error('type-error', $off, 'for collection must be a list, map or nil');
    }

    /**
     * Render a directive element once (§5.2): its unit, with the start tag's
     * directives stripped and the content (or data-zt-html) rendered.
     */
    private function renderElementBody(array $node, array $scope): string
    {
        // §5.7 once (evaluation step 3, after the loop and condition): a key used
        // before removes this element's unit and evaluates nothing on it or in it.
        // Its branch still counts as taken, so a following elsif/else is skipped.
        $onceKey = $node['onceKey'] ?? null;
        if ($onceKey !== null) {
            if (isset($this->onceUsed[$onceKey])) {
                return '';
            }
            $this->onceUsed[$onceKey] = true;
        }
        // §5.7 push: render the content with the variables of this place and add it
        // to the stack (a nested push completes first); output nothing here. What
        // is added is the element's unit, as if only data-zt-if="true" (§5.2).
        $pushDir = $node['pushDir'] ?? null;
        if ($pushDir !== null && $pushDir['pushName'] !== null) {
            $this->pushDepth++;
            try {
                $content = $this->elementUnit($node, $scope);
            } finally {
                $this->pushDepth--;
            }
            $this->addPush($pushDir['pushName'], $content);
            return '';
        }
        // §5.7 stack: the first rendered one claims the name and stands for every
        // push to it in the whole render (filled in after rendering); a later one
        // outputs nothing. A stack reached inside a running push is a render error.
        $stackDir = $node['stackDir'] ?? null;
        if ($stackDir !== null && $stackDir['stackName'] !== null) {
            if ($this->pushDepth > 0) {
                throw $this->src->error('invalid-directive', $stackDir['attr']['nameStart'], 'data-zt-stack inside a running data-zt-push');
            }
            $name = $stackDir['stackName'];
            if (!isset($this->stackClaimed[$name])) {
                $this->stackClaimed[$name] = true;
                return $this->stackPlaceholder($name);
            }
            return '';
        }
        $bd = $node['blockDir'];
        if ($bd !== null) {
            // A snippet outputs nothing where it is written (§5.6).
            if ($bd['kind'] === 'snippet') {
                return '';
            }
            // A fragment renders in place: evaluate its inputs in the outer scope
            // (step 3), then render the element in the isolated block scope. Its
            // slots are not filled in place (§5.6), so the caller is cleared.
            $blockScope = [];
            foreach ($bd['inputs'] as $in) {
                $blockScope[$in['name']] = $this->eval($in['expr'], $scope);
            }
            $prevCaller = $this->caller;
            $this->caller = null;
            try {
                return $this->elementUnit($node, $blockScope);
            } finally {
                $this->caller = $prevCaller;
            }
        }
        // A fill outputs nothing where it is written; it is rendered for its slot.
        if ($node['fillDir'] !== null) {
            return '';
        }
        return $this->elementUnit($node, $scope);
    }

    /** Collect a push's content (§5.7). A name joins the left-over order when it
     *  first gets non-empty content; empty content adds nothing. Appends in place
     *  with .= so many pushes to one stack are linear, not quadratic (R3). */
    private function addPush(string $name, string $content): void
    {
        if (!isset($this->stackContent[$name])) {
            $this->stackContent[$name] = '';
        }
        $this->stackContent[$name] .= $content;
        if ($content !== '' && !isset($this->stackFirstNonEmpty[$name])) {
            $this->stackFirstNonEmpty[$name] = true;
            $this->stackOrder[] = $name;
        }
    }

    /** The placeholder a first-rendered stack leaves in the output; its unit is
     *  replaced by the collected content once the whole render is complete. */
    private function stackPlaceholder(string $name): string
    {
        return $this->stackNonce . $name . "\x00";
    }

    /**
     * Finish a render (§5.7): replace each claimed stack's placeholder with all
     * content pushed to that name in the whole render, and collect the stacks
     * that were pushed but never rendered (left over), in the order they first
     * got non-empty content, leaving out stacks with only empty content.
     *
     * @return array{0: string, 1: ZtmlMap}
     */
    public function finalizeStacks(string $output): array
    {
        foreach ($this->stackClaimed as $name => $_) {
            $output = str_replace($this->stackPlaceholder($name), $this->stackContent[$name] ?? '', $output);
        }
        $stacks = new ZtmlMap();
        foreach ($this->stackOrder as $name) {
            if (!isset($this->stackClaimed[$name]) && ($this->stackContent[$name] ?? '') !== '') {
                $stacks->set($name, $this->stackContent[$name]);
            }
        }
        return [$output, $stacks];
    }

    /** The element's unit rendered once, with template unwrapping if needed. */
    private function elementUnit(array $node, array $scope): string
    {
        if (!$node['isTemplate']) {
            $leading = $this->rawBytes($node['unitStart'], $node['start']);
            $trailing = $this->rawBytes($node['end'], $node['unitEnd']);
            return $leading . $this->elementInner($node, $scope) . $trailing;
        }
        // Directive <template>: output the element unit with the opening and
        // closing tag units removed from inside it; parts of those units that
        // lie outside the element unit stay (§5.2 Whitespace).
        $openUnit = $node['openUnit'];
        $closeUnit = $node['closeUnit'];
        $regions = [];
        $oa = max($openUnit[0], $node['unitStart']);
        $ob = min($openUnit[1], $node['unitEnd']);
        if ($oa < $ob) {
            $regions[] = [$oa, $ob, 'skip'];
        }
        $ca = $node['unitStart'];
        $cb = $node['unitEnd'];
        if ($closeUnit !== null) {
            $ca = max($closeUnit[0], $node['unitStart']);
            $cb = min($closeUnit[1], $node['unitEnd']);
            if ($ca < $cb) {
                $regions[] = [$ca, $cb, 'skip'];
            }
        }
        // The content is the part of the element between the two tag units.
        $contentA = max($node['contentStart'], $ob);
        $contentB = min($node['contentEnd'], $ca);
        if ($contentA <= $contentB) {
            $regions[] = [$contentA, $contentB, 'content'];
        }
        return $this->walkRegions($node['unitStart'], $node['unitEnd'], $regions, $node, $scope);
    }

    /**
     * Walk [$start,$end) emitting raw bytes, skipping 'skip' regions and
     * rendering the 'content' region. Regions may touch but not overlap.
     */
    private function walkRegions(int $start, int $end, array $regions, array $node, array $scope): string
    {
        usort($regions, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
        $out = '';
        $cursor = $start;
        foreach ($regions as [$a, $b, $kind]) {
            $a = max($a, $start);
            $b = min($b, $end);
            if ($a > $b) {
                continue;
            }
            if ($a > $cursor) {
                $out .= $this->rawBytes($cursor, $a);
            }
            if ($kind === 'content') {
                $out .= $this->elementContent($node, $scope);
                $cursor = max($cursor, $b);
            } elseif ($a < $b) {
                $cursor = $b; // skip region
            }
        }
        if ($cursor < $end) {
            $out .= $this->rawBytes($cursor, $end);
        }
        return $out;
    }

    /** The rendered element: assembled start tag + content + end tag. */
    private function elementInner(array $node, array $scope): string
    {
        $out = $this->renderStartPlan($node['startPlan'], $node['lname'], $scope);
        $out .= $this->elementContent($node, $scope);
        if ($node['endTag'] !== null) {
            $out .= $this->rawBytes($node['endTag']['start'], $node['endTag']['end']);
        }
        return $out;
    }

    /**
     * Assemble a directive element's start tag (§5.2). The data decides which
     * bind/class attributes are left; removed directives are stripped with the
     * whitespace rule, and boolean bind attributes get a separating space.
     */
    private function renderStartPlan(array $plan, string $lname, array $scope): string
    {
        $items = $plan['items'];
        $n = count($items);
        // Evaluate kept attributes left to right (§5.2 evaluation order). A
        // static class attribute evaluates data-zt-class immediately after it;
        // without a static class, data-zt-class is evaluated at its own position.
        $text = [];
        $boolean = [];
        $removed = [];
        $classDir = null;
        foreach ($items as $item) {
            if ($item['kind'] === 'class') {
                $classDir = $item;
            }
        }
        $pluginIndices = $plan['plugins'] ?? [];
        if ($pluginIndices !== []) {
            $attrs = [];
            foreach ($items as $i => $item) {
                $gap = $item['sepText'] ?? $this->rawBytes($item['sep'][0], $item['sep'][1]);
                if ($item['kind'] === 'removed') {
                    $attrs[] = ['gap' => $gap, 'name' => '', 'lower' => '', 'omitted' => true,
                        'text' => '', 'bare' => false, 'value' => null, 'changed' => false,
                        'fromPlugin' => false, 'origIndex' => $i];
                } elseif ($item['kind'] === 'lit') {
                    $attrs[] = ['gap' => $gap, 'name' => $item['lower'] ?? '', 'lower' => $item['lower'] ?? '',
                        'omitted' => false, 'text' => $item['text'], 'bare' => $item['bare'],
                        'value' => null, 'changed' => false, 'fromPlugin' => false, 'origIndex' => $i];
                } elseif ($item['kind'] === 'static') {
                    if ($item['isClass'] && $classDir !== null) {
                        $tokens = $this->staticClassTokens($item, $scope);
                        $v = $this->evalClass($classDir, $scope);
                        $mapTokens = $v instanceof ZtmlMap ? $this->mapClassTokens($v) : [];
                        $tokens = $this->mergeTokens($tokens, $mapTokens);
                        $joined = implode(' ', $tokens);
                        $attrs[] = ['gap' => $gap, 'name' => $item['name'], 'lower' => $item['lower'],
                            'omitted' => false, 'text' => $item['name'] . '="' . $joined . '"', 'bare' => false,
                            'value' => References::decodeText($joined), 'changed' => false,
                            'fromPlugin' => false, 'origIndex' => $i];
                    } elseif (!$item['hasEquals']) {
                        $attrs[] = ['gap' => $gap, 'name' => $item['name'], 'lower' => $item['lower'],
                            'omitted' => false, 'text' => $item['name'], 'bare' => true,
                            'value' => true, 'changed' => false, 'fromPlugin' => false, 'origIndex' => $i];
                    } else {
                        $valText = $this->renderNodes($item['valNodes'], $scope);
                        $full = $this->rawBytes($item['nameStart'], $item['valueStart'])
                            . $valText . $this->rawBytes($item['valueEnd'], $item['attrEnd']);
                        $attrs[] = ['gap' => $gap, 'name' => $item['name'], 'lower' => $item['lower'],
                            'omitted' => false, 'text' => $full, 'bare' => false,
                            'value' => References::decodeText($valText), 'changed' => false,
                            'fromPlugin' => false, 'origIndex' => $i];
                    }
                } elseif ($item['kind'] === 'bind') {
                    $emit = $this->evalBind($item, $lname, $scope);
                    if ($emit === null) {
                        $attrs[] = ['gap' => $gap, 'name' => $item['target'], 'lower' => '',
                            'omitted' => true, 'text' => '', 'bare' => false, 'value' => null,
                            'exprOff' => $item['exprOff'], 'changed' => false, 'fromPlugin' => false, 'origIndex' => $i];
                    } else {
                        $attrs[] = ['gap' => $gap, 'name' => $item['target'], 'lower' => $item['lower'],
                            'omitted' => false, 'text' => $emit['text'], 'bare' => $emit['boolean'],
                            'value' => $emit['value'], 'exprOff' => $item['exprOff'],
                            'changed' => false, 'fromPlugin' => false, 'origIndex' => $i];
                    }
                } elseif ($item['kind'] === 'class') {
                    if ($plan['hasStaticClass']) {
                        $attrs[] = ['gap' => $gap, 'name' => '', 'lower' => '', 'omitted' => true,
                            'text' => '', 'bare' => false, 'value' => null, 'changed' => false,
                            'fromPlugin' => false, 'origIndex' => $i];
                    } else {
                        $v = $this->evalClass($item, $scope);
                        $tokens = $v instanceof ZtmlMap ? $this->mergeTokens([], $this->mapClassTokens($v)) : [];
                        if ($tokens !== []) {
                            $joined = implode(' ', $tokens);
                            $attrs[] = ['gap' => $gap, 'name' => 'class', 'lower' => 'class',
                                'omitted' => false, 'text' => 'class="' . $joined . '"', 'bare' => false,
                                'value' => References::decodeText($joined), 'changed' => false,
                                'fromPlugin' => false, 'origIndex' => $i];
                        } else {
                            $attrs[] = ['gap' => $gap, 'name' => '', 'lower' => '', 'omitted' => true,
                                'text' => '', 'bare' => false, 'value' => null, 'changed' => false,
                                'fromPlugin' => false, 'origIndex' => $i];
                        }
                    }
                }
            }
            $attrs = PluginRunner::apply($lname, $attrs, $this->plugins, $pluginIndices);
            foreach ($attrs as $a) {
                if (!$a['omitted'] && is_array($a['value'])) {
                    throw $this->src->error('type-error', $a['exprOff'], 'data-zt-bind needs a scalar value');
                }
            }
            return PluginRunner::assembleTag(
                $this->rawBytes($plan['head'][0], $plan['head'][1]),
                $attrs,
                $this->rawBytes($plan['tail'][0], $plan['tail'][1]),
            );
        }

        $assembled = [];
        foreach ($items as $i => $item) {
            $gap = $item['sepText'] ?? $this->rawBytes($item['sep'][0], $item['sep'][1]);
            if ($item['kind'] === 'removed') {
                $assembled[] = ['gap' => $gap, 'omitted' => true, 'text' => '', 'bare' => false];
            } elseif ($item['kind'] === 'lit') {
                $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => $item['text'], 'bare' => $item['bare']];
            } elseif ($item['kind'] === 'static') {
                if ($item['isClass'] && $classDir !== null) {
                    // Replace the static class in place with the merged tokens.
                    $tokens = $this->staticClassTokens($item, $scope);
                    $v = $this->evalClass($classDir, $scope);
                    $mapTokens = $v instanceof ZtmlMap ? $this->mapClassTokens($v) : [];
                    $tokens = $this->mergeTokens($tokens, $mapTokens);
                    $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => $item['name'] . '="' . implode(' ', $tokens) . '"', 'bare' => false];
                } else {
                    $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => $this->renderNodes($item['nodes'], $scope), 'bare' => false];
                }
            } elseif ($item['kind'] === 'bind') {
                $emit = $this->evalBind($item, $lname, $scope);
                if ($emit === null) {
                    $assembled[] = ['gap' => $gap, 'omitted' => true, 'text' => '', 'bare' => false];
                } else {
                    $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => $emit['text'], 'bare' => $emit['boolean']];
                }
            } elseif ($item['kind'] === 'class') {
                if ($plan['hasStaticClass']) {
                    $assembled[] = ['gap' => $gap, 'omitted' => true, 'text' => '', 'bare' => false];
                } else {
                    $v = $this->evalClass($item, $scope);
                    $tokens = $v instanceof ZtmlMap ? $this->mergeTokens([], $this->mapClassTokens($v)) : [];
                    if ($tokens !== []) {
                        $assembled[] = ['gap' => $gap, 'omitted' => false, 'text' => 'class="' . implode(' ', $tokens) . '"', 'bare' => false];
                    } else {
                        $assembled[] = ['gap' => $gap, 'omitted' => true, 'text' => '', 'bare' => false];
                    }
                }
            }
        }
        return PluginRunner::assembleTag(
            $this->rawBytes($plan['head'][0], $plan['head'][1]),
            $assembled,
            $this->rawBytes($plan['tail'][0], $plan['tail'][1]),
        );
    }

    /** Evaluate a class directive: map or nil, else type-error (§5.2). */
    private function evalClass(array $item, array $scope): mixed
    {
        $v = $this->eval($item['expr'], $scope);
        if ($v === null || $v instanceof ZtmlMap) {
            return $v;
        }
        throw $this->src->error('type-error', $item['exprOff'], 'data-zt-class needs a map or nil');
    }

    /** Evaluate a bind directive: null when omitted, else the attribute text. */
    private function evalBind(array $item, string $lname, array $scope): ?array
    {
        $v = $this->eval($item['expr'], $scope);
        if ($v === null || $v === false) {
            return null;
        }
        if ($v === true) {
            return ['text' => $item['target'], 'boolean' => true, 'value' => true];
        }
        if (is_string($v) || is_float($v)) {
            $printed = is_string($v) ? $v : Number::toString($v);
            if (AttributeCheck::classify($item['target'], $lname) === 'url') {
                if (AttributeCheck::valueRefused(AttributeCheck::detectScheme($printed, []))) {
                    $printed = 'about:invalid#ztml';
                }
            }
            return ['text' => $item['target'] . '="' . Escape::html($printed) . '"', 'boolean' => false, 'value' => $printed];
        }
        if ($item['allowComplex'] ?? false) {
            return ['text' => '', 'boolean' => false, 'value' => PluginRunner::toHostValue($v)];
        }
        throw $this->src->error('type-error', $item['exprOff'], 'data-zt-bind needs a scalar value');
    }

    /** Tokens of a static class attribute's rendered value (§5.2 Classes). */
    private function staticClassTokens(array $item, array $scope): array
    {
        if (!$item['hasEquals']) {
            return [];
        }
        $vs = $item['valueStart'];
        $ve = $item['valueEnd'];
        $value = '';
        $cursor = $vs;
        foreach ($item['valueInterps'] as $interp) {
            $value .= str_replace('"', '&#34;', $this->rawBytes($cursor, $interp['start']));
            $value .= $this->asString($this->eval($interp['node'], $scope), $interp, true);
            $cursor = $interp['end'];
        }
        $value .= str_replace('"', '&#34;', $this->rawBytes($cursor, $ve));
        return $this->splitTokens($value);
    }

    /** Truthy map entries' keys split on whitespace and escaped (§5.2). */
    private function mapClassTokens(ZtmlMap $map): array
    {
        $tokens = [];
        foreach ($map->entries() as [$key, $value]) {
            if (Value::truthy($value)) {
                foreach ($this->splitTokens($key) as $piece) {
                    $tokens[] = Escape::html($piece);
                }
            }
        }
        return $tokens;
    }

    /** Split on runs of §6 whitespace, keeping the first occurrence of each. */
    private function splitTokens(string $s): array
    {
        $tokens = [];
        $seen = [];
        foreach (preg_split('/[ \t\n\f\r]+/', $s, -1, PREG_SPLIT_NO_EMPTY) as $p) {
            if (!isset($seen[$p])) {
                $seen[$p] = true;
                $tokens[] = $p;
            }
        }
        return $tokens;
    }

    /** Append tokens not already present, in order (§5.2). */
    private function mergeTokens(array $base, array $extra): array
    {
        $seen = [];
        foreach ($base as $t) {
            $seen[$t] = true;
        }
        foreach ($extra as $t) {
            if (!isset($seen[$t])) {
                $seen[$t] = true;
                $base[] = $t;
            }
        }
        return $base;
    }

    /** The element content: data-zt-html raw string, a data-zt-render target, or
     *  the rendered children. */
    private function elementContent(array $node, array $scope): string
    {
        if ($node['htmlDir'] !== null) {
            $v = $this->eval($node['htmlDir']['expr'], $scope);
            if ($v === null) {
                return '';
            }
            if (!is_string($v)) {
                throw $this->src->error('type-error', $node['htmlDir']['exprOff'], 'data-zt-html needs a string or nil');
            }
            return $v;
        }
        if ($node['renderDir'] !== null) {
            return $this->renderTarget($node, $scope);
        }
        if ($node['slotDir'] !== null) {
            return $this->renderSlotContent($node, $scope);
        }
        if ($node['jsonDir'] !== null) {
            // data-zt-json: any value serialized as §7.1 JSON, not HTML-escaped.
            $v = $this->eval($node['jsonDir']['expr'], $scope);
            return Json::encode($v);
        }
        if ($node['mergeDir'] !== null) {
            // data-zt-json-merge: the value must be a map or nil (§7.2); apply it
            // as a merge patch to the compile-time body, then serialize (§7.1).
            $v = $this->eval($node['mergeDir']['expr'], $scope);
            if ($v !== null && !$v instanceof ZtmlMap) {
                throw $this->src->error('type-error', $node['mergeDir']['exprOff'], 'data-zt-json-merge needs a map or nil');
            }
            return Json::encode(JsonScript::mergePatch($node['mergeBody'], $v));
        }
        return $this->renderNodes($node['children'], $scope);
    }

    /** Render a standalone directive element (for/condition handled here). */
    private function renderElement(array $node, array $scope): string
    {
        return $this->renderBranch($node, $scope);
    }

    private function output(mixed $value, array $node): string
    {
        return $this->asString($value, $node, true);
    }

    /** The printed form of a value (§4.5); $escape applies §8.1 to strings. */
    private function asString(mixed $value, array $node, bool $escape): string
    {
        if ($value === null) {
            return '';
        }
        if (is_string($value)) {
            return $escape ? Escape::html($value) : $value;
        }
        if (is_float($value)) {
            return Number::toString($value);
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        // list or map (§4.5)
        if ($this->mode === 'strict') {
            throw $this->src->error('not-printable', $node['off'], 'cannot print a list or map in strict mode');
        }
        return '';
    }

    /**
     * Render an attribute value with its URL (§8.3) or CSS (§8.4) check.
     * Literal template bytes are output unchanged (references not decoded);
     * only interpolated values are escaped. Interpolations are evaluated and
     * printed left to right, so the first error reached is reported (§3, §5.2).
     * The URL check runs on the whole value before escaping, with template '&'
     * marked for the "unclear" rule; building that value prints each part in
     * order too, so an unprintable earlier value errors before a later lookup.
     */
    private function renderAttrValue(array $node, array $scope): string
    {
        $text = $this->src->text;
        if ($node['check'] === 'url' && $node['renderCheck']) {
            $checkValue = '';
            $amps = [];
            $printed = [];
            foreach ($node['parts'] as $idx => $part) {
                if ($part['kind'] === 'raw') {
                    $lit = substr($text, $part['start'], $part['end'] - $part['start']);
                    for ($k = 0; $k < strlen($lit); $k++) {
                        if ($lit[$k] === '&') {
                            $amps[strlen($checkValue) + $k] = true;
                        }
                    }
                    $checkValue .= $lit;
                } else {
                    $v = $this->eval($part['node'], $scope);
                    $printed[$idx] = $this->asString($v, $part, false);
                    $checkValue .= $printed[$idx];
                }
            }
            if (AttributeCheck::valueRefused(AttributeCheck::detectScheme($checkValue, $amps))) {
                return 'about:invalid#ztml';
            }
            $out = '';
            foreach ($node['parts'] as $idx => $part) {
                if ($part['kind'] === 'raw') {
                    $out .= substr($text, $part['start'], $part['end'] - $part['start']);
                } else {
                    $out .= Escape::html($printed[$idx]);
                }
            }
            return $out;
        }
        // CSS or an already-decided URL: print each part left to right.
        $out = '';
        foreach ($node['parts'] as $idx => $part) {
            if ($part['kind'] === 'raw') {
                $out .= substr($text, $part['start'], $part['end'] - $part['start']);
                continue;
            }
            $v = $this->eval($part['node'], $scope);
            if ($node['check'] === 'css' && is_string($v)) {
                // CSS (§8.4): a printed string with any other character is refused.
                $out .= AttributeCheck::cssAllowed($v) ? Escape::html($v) : 'ztml-invalid';
            } else {
                $out .= $this->asString($v, $part, true);
            }
        }
        return $out;
    }

    private function eval(array $node, array $scope): mixed
    {
        switch ($node['kind']) {
            case 'lit':
                return $node['value'];
            case 'app':
                // A registered key without a value is nil, never missing (§4.7).
                return $this->app->has($node['key']) ? $this->app->get($node['key']) : null;
            case 'var':
                if (array_key_exists($node['name'], $scope)) {
                    return $scope[$node['name']];
                }
                if ($this->mode === 'strict') {
                    throw $this->src->error('missing-value', $node['off'], 'missing value: ' . $node['name']);
                }
                return null;
            case 'group':
                return $this->eval($node['inner'], $scope);
            case 'postfix':
                return $this->evalPostfix($node, $scope);
            case 'cmp':
                return $this->evalCmp($node, $scope);
            case 'logic':
                return $this->evalLogic($node, $scope);
            case 'not':
                return !Value::truthy($this->eval($node['inner'], $scope));
            case 'range':
                return $this->evalRange($node, $scope);
            case 'list':
                $items = [];
                foreach ($node['items'] as $item) {
                    $items[] = $this->eval($item, $scope);
                }
                return new ZtmlList($items);
            case 'map':
                $map = new ZtmlMap();
                foreach ($node['entries'] as [$key, $valueExpr]) {
                    $map->set($key, $this->eval($valueExpr, $scope));
                }
                return $map;
            case 'pipe':
                $value = $this->eval($node['input'], $scope);
                foreach ($node['filters'] as $filter) {
                    $args = [];
                    foreach ($filter['args'] as $arg) {
                        $args[] = $this->eval($arg, $scope);
                    }
                    $value = isset($this->hostFilters[$filter['name']])
                        ? Filters::applyHost($filter['name'], $value, $args, $this->hostFilters[$filter['name']], $filter['off'], $this->src)
                        : Filters::apply($filter['name'], $value, $args, $filter['off'], $this->src, $this->mode);
                }
                return $value;
            default:
                throw new \RuntimeException('expression not implemented in this slice: ' . $node['kind']);
        }
    }

    private function evalCmp(array $node, array $scope): mixed
    {
        $op = $node['op'];
        $leftEmpty = $node['left']['kind'] === 'empty';
        $rightEmpty = $node['right']['kind'] === 'empty';
        $left = $leftEmpty ? null : $this->eval($node['left'], $scope);
        $right = $rightEmpty ? null : $this->eval($node['right'], $scope);

        if ($op === '==' || $op === '!=') {
            if ($leftEmpty && $rightEmpty) {
                $eq = true;
            } elseif ($leftEmpty) {
                $eq = Value::isEmpty($right);
            } elseif ($rightEmpty) {
                $eq = Value::isEmpty($left);
            } else {
                $eq = Value::equals($left, $right);
            }
            return $op === '==' ? $eq : !$eq;
        }
        if ($op === 'contains') {
            return $this->evalContains($left, $right, $node['off']);
        }
        // Ordering (§5.4): only number/number or string/string.
        if (is_float($left) && is_float($right)) {
            return match ($op) {
                '<' => $left < $right,
                '<=' => $left <= $right,
                '>' => $left > $right,
                '>=' => $left >= $right,
            };
        }
        if (is_string($left) && is_string($right)) {
            // strcmp, not <=>: PHP's spaceship compares two numeric strings as
            // numbers ("10" > "9"), but ztml orders strings by code point (§5.4;
            // review G2). UTF-8 byte order is code-point order.
            $c = strcmp($left, $right);
            return match ($op) {
                '<' => $c < 0,
                '<=' => $c <= 0,
                '>' => $c > 0,
                '>=' => $c >= 0,
            };
        }
        throw $this->src->error('type-error', $node['off'], 'ordering needs two numbers or two strings');
    }

    private function evalContains(mixed $a, mixed $b, int $off): bool
    {
        if (is_string($a)) {
            if (is_string($b)) {
                return strpos($a, $b) !== false; // "" is a substring of every string
            }
            if ($b === null) {
                return false;
            }
            throw $this->src->error('type-error', $off, 'string contains needs a string or nil');
        }
        if ($a instanceof ZtmlList) {
            foreach ($a->items as $item) {
                if (Value::equals($item, $b)) {
                    return true;
                }
            }
            return false;
        }
        if ($a instanceof ZtmlMap) {
            if (is_string($b)) {
                return $a->has($b);
            }
            if ($b === null) {
                return false;
            }
            throw $this->src->error('type-error', $off, 'map contains needs a string or nil');
        }
        if ($a === null) {
            return false;
        }
        throw $this->src->error('type-error', $off, 'contains needs a string, list, map or nil on the left');
    }

    private function evalLogic(array $node, array $scope): bool
    {
        $left = $this->eval($node['left'], $scope);
        if ($node['op'] === 'and') {
            if (!Value::truthy($left)) {
                return false;
            }
            return Value::truthy($this->eval($node['right'], $scope));
        }
        if (Value::truthy($left)) {
            return true;
        }
        return Value::truthy($this->eval($node['right'], $scope));
    }

    private function evalRange(array $node, array $scope): ZtmlList
    {
        $start = $this->eval($node['start'], $scope);
        $end = $this->eval($node['end'], $scope);
        if (!is_float($start) || !is_float($end)
            || !Number::isSafeInteger($start) || !Number::isSafeInteger($end)) {
            throw $this->src->error('type-error', $node['off'], 'range bounds must be safe integers');
        }
        if ($start > $end) {
            return new ZtmlList([]);
        }
        if ($end - $start + 1 > 10000) {
            throw $this->src->error('limit-exceeded', $node['off'], 'range exceeds 10000 items');
        }
        $items = [];
        for ($v = $start; $v <= $end; $v += 1.0) {
            $items[] = $v;
        }
        return new ZtmlList($items);
    }

    private function evalPostfix(array $node, array $scope): mixed
    {
        $head = $node['head'];
        $primary = $node['primary'];
        if ($primary['kind'] === 'var') {
            $present = array_key_exists($primary['name'], $scope);
            $value = $present ? $scope[$primary['name']] : null;
            $missing = !$present;
        } else {
            $value = $this->eval($primary, $scope);
            $missing = false;
        }
        if ($node['primaryOptional'] && ($missing || $value === null)) {
            return null;
        }
        if ($missing) {
            if ($this->mode === 'strict') {
                throw $this->src->error('missing-value', $head, 'missing value: ' . $primary['name']);
            }
            $value = null;
        }
        foreach ($node['steps'] as $step) {
            if ($step['op'] === 'index') {
                $key = $this->eval($step['key'], $scope);
            } else {
                $key = $step['key'];
            }
            [$value, $missing] = self::lookup($value, $key, $step['op']);
            if ($step['optional'] && ($missing || $value === null)) {
                return null;
            }
            if ($missing) {
                if ($this->mode === 'strict') {
                    throw $this->src->error('missing-value', $head, 'missing lookup');
                }
                $value = null;
            }
        }
        return $value;
    }

    /**
     * A lookup (§4.3). Returns [value, missing]. Built-in properties need a
     * dot; a map key wins over a built-in property.
     *
     * @return array{0: mixed, 1: bool}
     */
    public static function lookup(mixed $value, mixed $key, string $op): array
    {
        if ($op === 'dot') {
            if ($value instanceof ZtmlMap) {
                if ($value->has($key)) {
                    return [$value->get($key), false];
                }
                if ($key === 'size') {
                    return [(float) $value->count(), false];
                }
                return [null, true];
            }
            if ($value instanceof ZtmlList) {
                $n = $value->count();
                if ($key === 'size') {
                    return [(float) $n, false];
                }
                if ($key === 'first') {
                    return $n > 0 ? [$value->items[0], false] : [null, true];
                }
                if ($key === 'last') {
                    return $n > 0 ? [$value->items[$n - 1], false] : [null, true];
                }
                return [null, true];
            }
            if (is_string($value)) {
                if ($key === 'size') {
                    return [(float) Utf8::count($value), false];
                }
                return [null, true];
            }
            return [null, true];
        }
        // Bracket lookup.
        if (is_string($key) && $value instanceof ZtmlMap) {
            return $value->has($key) ? [$value->get($key), false] : [null, true];
        }
        if (is_float($key) && $value instanceof ZtmlList) {
            if (floor($key) !== $key) {
                return [null, true]; // fractional index
            }
            $n = $value->count();
            if ($key >= $n || $key < -$n) {
                return [null, true];
            }
            $idx = (int) $key;
            if ($idx < 0) {
                $idx += $n;
            }
            return [$value->items[$idx], false];
        }
        return [null, true];
    }
}
