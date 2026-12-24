<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The HTML scanner (§6). Splits the template into tokens without repairing
 * anything: everything ztml does not remove or replace is output byte for
 * byte. Expressions are read afterwards, only where §6.3 allows them.
 *
 * Whitespace here means TAB, LF, FF, CR and SPACE (§6); letters are [A-Za-z];
 * names are compared without regard to ASCII case.
 *
 * The scanner collects compile errors with their offsets instead of throwing,
 * so the earliest-position rule of §3 can be applied once parsing is done.
 */
final class Scanner
{
    private const RAW_TEXT = ['iframe', 'noembed', 'noframes', 'script', 'style', 'xmp'];
    private const TEXT_ONLY = ['textarea', 'title'];
    public const VOID = ['area', 'base', 'br', 'col', 'embed', 'hr', 'img', 'input',
        'link', 'meta', 'source', 'track', 'wbr'];

    /** Whether an element has special content (§6.2). */
    public static function isSpecial(string $lname): bool
    {
        return in_array($lname, self::RAW_TEXT, true) || in_array($lname, self::TEXT_ONLY, true);
    }

    /**
     * Whether a start tag with `/` directly before `>` self-closes in its context
     * (§5.2). It does if it is `svg` or `math`, or if it is in SVG or MathML; never
     * for `template`, `foreignObject`, `noscript` or the special elements (§6.2).
     * Shared by the scanner's open-element stack and the tree builder so the two
     * agree on what is open (review PHP-2).
     */
    public static function selfClosesIn(string $lname, bool $svgMath): bool
    {
        if ($lname === 'template' || $lname === 'foreignobject' || $lname === 'noscript'
            || self::isSpecial($lname)) {
            return false;
        }
        if ($lname === 'svg' || $lname === 'math') {
            return true;
        }
        return $svgMath;
    }

    private readonly string $s;
    private readonly int $n;
    private int $i = 0;
    private array $tokens = [];
    private array $errors = [];
    private bool $aborted = false;
    /**
     * True when the file broke off inside a construct that could not be read to
     * its end (a start/end tag, declaration, comment, or a special element
     * without its end tag). Then the unclosed-element check at EOF is suppressed
     * (§3, §5.2; review H2). A content/interpolation error that leaves every
     * construct readable does not set it.
     */
    private bool $breakOff = false;
    private bool $outputSeen = false;
    private bool $propsSeen = false;
    private bool $assignSeen = false;
    private bool $layoutSeen = false;
    private ?array $props = null;
    /** Offset of an ordinary comment that never closed (§5.6 file-run-into), or null. */
    private ?int $unclosedCommentOff = null;
    /**
     * Open elements as written in the file (§5.2), for the §6.2 rules about
     * markup browsers read differently. A start tag pushes (unless void or
     * self-closing); an end tag pops to the nearest matching name. This is the
     * raw tag stack, not the directive tree: the rules look only at the file.
     * @var list<string>
     */
    private array $openStack = [];

    public function __construct(private readonly Source $src)
    {
        $this->s = $src->text;
        $this->n = strlen($this->s);
    }

    /** @return array{tokens: list<array>, errors: list<array>, props: ?array, aborted: bool, breakOff: bool} */
    public function scan(): array
    {
        while ($this->i < $this->n && !$this->aborted) {
            if ($this->markupStart($this->i)) {
                $d = $this->s[$this->i + 1];
                if ($d === '/') {
                    $this->endTag();
                } elseif ($d === '!') {
                    $this->bang();
                } elseif ($d === '?') {
                    $this->declaration();
                } else {
                    $this->startTag();
                }
            } else {
                $this->text();
            }
        }
        // A '<' in text as the file's last character (§5.6 file-run-into). It is
        // text only when the file did not break off inside a construct and the
        // last token is text (a '<' at EOF is not a markup start, §6.1).
        $trailingLessOff = null;
        $nt = count($this->tokens);
        if (!$this->aborted && $this->n > 0 && $this->s[$this->n - 1] === '<'
            && $nt > 0 && $this->tokens[$nt - 1]['kind'] === 'text') {
            $trailingLessOff = $this->n - 1;
        }
        return ['tokens' => $this->tokens, 'errors' => $this->errors, 'props' => $this->props,
            'aborted' => $this->aborted, 'breakOff' => $this->breakOff,
            'unclosedCommentOff' => $this->unclosedCommentOff, 'trailingLessOff' => $trailingLessOff];
    }

    private function err(string $code, int $offset, string $message): void
    {
        $this->errors[] = ['code' => $code, 'offset' => $offset, 'message' => $message];
    }

    private function abort(string $code, int $offset, string $message, bool $breakOff = true): void
    {
        $this->err($code, $offset, $message);
        $this->aborted = true;
        if ($breakOff) {
            $this->breakOff = true;
        }
    }

    public static function ws(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\f" || $c === "\r";
    }

    /** Whitespace in a statement comment (§5.3): spaces, tabs, CR and LF; not FF. */
    private static function stmtWs(string $c): bool
    {
        return $c === ' ' || $c === "\t" || $c === "\n" || $c === "\r";
    }

    private static function letter(string $c): bool
    {
        return ($c >= 'A' && $c <= 'Z') || ($c >= 'a' && $c <= 'z');
    }

    private function markupStart(int $j): bool
    {
        if ($this->s[$j] !== '<' || $j + 1 >= $this->n) {
            return false;
        }
        $d = $this->s[$j + 1];
        return self::letter($d) || $d === '/' || $d === '!' || $d === '?';
    }

    private function findMarkupStart(int $from): int
    {
        for ($j = $from; $j < $this->n; $j++) {
            if ($this->markupStart($j)) {
                return $j;
            }
        }
        return $this->n;
    }

    // ---- Markup browsers read differently (§6.2) ---------------------------

    /** Push an open element (a readable, non-void, non-self-closing start tag). */
    private function pushOpen(string $lname): void
    {
        $this->openStack[] = $lname;
    }

    /** Pop to the nearest matching open element; a stray end tag pops nothing. */
    private function popTo(string $lname): void
    {
        for ($k = count($this->openStack) - 1; $k >= 0; $k--) {
            if ($this->openStack[$k] === $lname) {
                while (count($this->openStack) > $k) {
                    array_pop($this->openStack);
                }
                return;
            }
        }
    }

    private function noscriptOpen(): bool
    {
        return in_array('noscript', $this->openStack, true);
    }

    /**
     * Whether any open svg or math element surrounds this point, also through a
     * foreignObject (§6.2). Unlike inSvgMath() this does not reset at a
     * foreignObject: markup in raw text and moved markup are errors anywhere inside
     * an open svg or math, because a browser reads them as foreign content there.
     */
    private function anySvgMathOpen(): bool
    {
        foreach ($this->openStack as $e) {
            if ($e === 'svg' || $e === 'math') {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether the element is in SVG or MathML (§5.2): the innermost open
     * svg/math/foreignObject around it is svg or math. A foreignObject only
     * counts as the HTML boundary when the innermost open svg/math around it is
     * svg; in math browsers don't know it, so it is transparent there.
     */
    private function inSvgMath(): bool
    {
        for ($k = count($this->openStack) - 1; $k >= 0; $k--) {
            $e = $this->openStack[$k];
            if ($e === 'svg' || $e === 'math') {
                return true;
            }
            if ($e === 'foreignobject') {
                // The innermost open svg/math around this foreignObject decides:
                // svg -> HTML (false), math -> still MathML (true), none -> HTML.
                for ($m = $k - 1; $m >= 0; $m--) {
                    if ($this->openStack[$m] === 'svg') {
                        return false;
                    }
                    if ($this->openStack[$m] === 'math') {
                        return true;
                    }
                }
                return false;
            }
        }
        return false;
    }

    /**
     * First `</noscript` (ASCII case-insensitive) followed by whitespace, / or >
     * in [$from, $end), or -1. The following character may sit just past $end
     * (the `>` that ends an unquoted value or a declaration), so it is bounded
     * by the file, not by $end. With JavaScript on a browser ends <noscript>
     * there, so markup that looks like text here could run (§6.2).
     */
    private function findNoscriptEnd(int $from, int $end): int
    {
        for ($j = $from; $j < $end; $j++) {
            if ($this->s[$j] !== '<' || $j + 10 >= $this->n || $this->s[$j + 1] !== '/') {
                continue;
            }
            if (strtolower(substr($this->s, $j, 10)) !== '</noscript') {
                continue;
            }
            $c = $this->s[$j + 10];
            if (self::ws($c) || $c === '/' || $c === '>') {
                return $j;
            }
        }
        return -1;
    }

    /**
     * First '<' in [$from, $end) that lies outside every {{ }} interpolation of
     * $interps (the ones collected for this attribute value), or -1. Inside an
     * open <noscript> a printed value could complete the </noscript end tag, so
     * any '<' written outside {{ }} in an attribute value is a syntax-error;
     * inside {{ }} nothing is checked (§6.2). $interps is in source order and
     * within [$from, $end].
     *
     * @param list<array> $interps
     */
    private function findLessOutsideInterps(int $from, int $end, array $interps): int
    {
        $pos = $from;
        foreach ($interps as $tok) {
            $off = strpos($this->s, '<', $pos);
            if ($off !== false && $off < $tok['start']) {
                return $off;
            }
            $pos = $tok['end'];
        }
        $off = strpos($this->s, '<', $pos);
        return ($off !== false && $off < $end) ? $off : -1;
    }

    // ---- Text and interpolations -----------------------------------------

    private function text(): void
    {
        $start = $this->i;
        $end = $this->findMarkupStart($start);
        $this->textParts($start, $end, null);
        $this->i = $end;
    }

    /**
     * Scan [$start, $end) as text: literal raw runs and {{ }} interpolations.
     * $attrName is null in text, or the attribute name inside a quoted value.
     */
    private function textParts(int $start, int $end, ?string $attrName): array
    {
        $parts = [];
        $rawStart = $start;
        $j = $start;
        $hasInterp = false;
        $hasOutput = false;
        while ($j < $end) {
            if ($this->s[$j] === '{' && $j + 1 < $end && $this->s[$j + 1] === '{') {
                if ($j > 0 && $this->s[$j - 1] === '<') {
                    $this->err('invalid-interpolation', $j, '{{ }} directly after a text "<"');
                }
                if ($j > $rawStart) {
                    $parts[] = ['kind' => 'raw', 'start' => $rawStart, 'end' => $j];
                }
                [$tok, $next, $ok] = $this->scanInterp($j, $end, $attrName);
                if (!$ok) {
                    if ($tok !== null) {
                        $parts[] = $tok; // parse it so an earlier inner error is reported (§3)
                    }
                    $this->emitText($parts, $start, $end, true, true);
                    // Keep reading tokens to the end of the file: an unclosed {{ in
                    // text does not make the tags after it unknown, so a directive
                    // element that does have its end tag is not "unclosed" (§5.2,
                    // §3; review J1). The earliest error still wins.
                    return $parts;
                }
                $parts[] = $tok;
                $hasInterp = true;
                $j = $next;
                $rawStart = $next;
                continue;
            }
            $j++;
        }
        if ($rawStart < $end) {
            $parts[] = ['kind' => 'raw', 'start' => $rawStart, 'end' => $end];
        }
        foreach ($parts as $p) {
            if ($p['kind'] === 'interp') {
                $hasOutput = true;
            } elseif (!$this->allPropsWhitespace($p['start'], $p['end'])) {
                $hasOutput = true;
            }
        }
        $this->emitText($parts, $start, $end, $hasInterp, $hasOutput);
        return $parts;
    }

    private function emitText(array $parts, int $start, int $end, bool $hasInterp, bool $hasOutput): void
    {
        if ($parts !== []) {
            $this->tokens[] = ['kind' => 'text', 'start' => $start, 'end' => $end, 'parts' => $parts];
        }
        if ($hasOutput) {
            $this->outputSeen = true;
        }
    }

    /** Only spaces, tabs, CR and LF (§5.3 "whitespace" before @props). */
    private function allPropsWhitespace(int $start, int $end): bool
    {
        for ($j = $start; $j < $end; $j++) {
            $c = $this->s[$j];
            if ($c !== ' ' && $c !== "\t" && $c !== "\r" && $c !== "\n") {
                return false;
            }
        }
        return true;
    }

    /**
     * Scan one interpolation from its {{ at $open, bounded by $regionEnd
     * (end of the text token or the quoted attribute value). Character
     * references are decoded once (§6.4); the interpolation ends at the first
     * }} outside a string literal (§4.5).
     *
     * @return array{0: ?array, 1: int, 2: bool}
     */
    private function scanInterp(int $open, int $regionEnd, ?string $attrName): array
    {
        $chars = [];
        $offs = [];
        $i = $open + 2;
        $inString = false;
        $quote = '';
        $strStart = 0;
        $escaped = false;
        $prevBrace = false;
        $decodeErrorOff = -1;
        while ($i < $regionEnd) {
            [$c, $off, $bad, $i] = References::at($this->s, $i, $regionEnd);
            if ($bad) {
                $errOff = $inString ? $strStart : $off;
                $this->err('syntax-error', $errOff, 'unsupported character reference');
                if ($decodeErrorOff < 0) {
                    $decodeErrorOff = $errOff;
                }
                $prevBrace = false;
                if (!$inString) {
                    // Outside a string an unsupported reference is a token that
                    // doesn't fit: it must not disappear and join its neighbors
                    // (§6.4; review A3). Expr's lexer rejects this character at
                    // the '&' position.
                    $chars[] = "\0";
                    $offs[] = $off;
                }
                continue;
            }
            if ($inString) {
                $chars[] = $c;
                $offs[] = $off;
                $prevBrace = false;
                if ($c === "\r" || $c === "\n") {
                    $this->err('syntax-error', $strStart, 'unclosed string (line break)');
                    return [$this->unclosedInterp($open, $regionEnd, $attrName, $chars, $offs, $decodeErrorOff), $regionEnd, false];
                }
                if ($escaped) {
                    $escaped = false;
                } elseif ($c === '\\') {
                    $escaped = true;
                } elseif ($c === $quote) {
                    $inString = false;
                }
                continue;
            }
            if ($c === '"' || $c === "'") {
                $inString = true;
                $quote = $c;
                $strStart = $off;
                $chars[] = $c;
                $offs[] = $off;
                $prevBrace = false;
                continue;
            }
            if ($c === '}') {
                if ($prevBrace) {
                    $firstBraceOff = $offs[count($offs) - 1];
                    array_pop($chars);
                    array_pop($offs);
                    $tok = [
                        'kind' => 'interp', 'start' => $open, 'end' => $i,
                        'chars' => $chars, 'offsets' => $offs,
                        'exprEnd' => $firstBraceOff, 'attrName' => $attrName,
                        'decodeErrorOff' => $decodeErrorOff,
                    ];
                    return [$tok, $i, true];
                }
                $chars[] = $c;
                $offs[] = $off;
                $prevBrace = true;
                continue;
            }
            $chars[] = $c;
            $offs[] = $off;
            $prevBrace = false;
        }
        if ($inString) {
            $this->err('syntax-error', $strStart, 'unclosed string');
        } else {
            $this->err('syntax-error', $open, 'unclosed interpolation');
        }
        return [$this->unclosedInterp($open, $regionEnd, $attrName, $chars, $offs, $decodeErrorOff), $regionEnd, false];
    }

    /**
     * A partial token for an unclosed interpolation/string. It carries the
     * characters decoded so far so the expression is still parsed and any
     * earlier error inside it is reported (§3), and so the place of the {{ is
     * checked even though it is unclosed (§6.3, §8.5; review F2/A1/A2).
     */
    private function unclosedInterp(int $open, int $regionEnd, ?string $attrName, array $chars, array $offs, int $decodeErrorOff = -1): array
    {
        return [
            'kind' => 'interp', 'start' => $open, 'end' => $regionEnd,
            'chars' => $chars, 'offsets' => $offs,
            'exprEnd' => $regionEnd, 'attrName' => $attrName, 'unclosed' => true,
            // Keep the first decode-error offset so a filter whose argument span
            // contains it still suppresses its name/arity note (§5.4; review J3).
            'decodeErrorOff' => $decodeErrorOff,
        ];
    }

    // ---- Comments and declarations ---------------------------------------

    private function bang(): void
    {
        $start = $this->i;
        if (substr($this->s, $start, 4) === '<!--') {
            $this->comment();
            return;
        }
        if (substr($this->s, $start, 9) === '<![CDATA[') {
            $this->abort('syntax-error', $start, '<![CDATA[ is not allowed');
            return;
        }
        $this->declaration();
    }

    private function declaration(): void
    {
        $start = $this->i;
        $j = strpos($this->s, '>', $start);
        if ($j === false) {
            $this->abort('syntax-error', $start, 'declaration without ">"');
            return;
        }
        if ($this->noscriptOpen()) {
            $off = $this->findNoscriptEnd($start, $j);
            if ($off >= 0) {
                $this->err('syntax-error', $off, '</noscript inside a declaration in <noscript>');
            }
        }
        $this->tokens[] = ['kind' => 'decl', 'start' => $start, 'end' => $j + 1];
        $this->outputSeen = true;
        $this->i = $j + 1;
    }

    private function comment(): void
    {
        $start = $this->i;
        $after = $start + 4;
        $closed = false;
        $delimLen = 0;
        if ($after < $this->n && $this->s[$after] === '>') {
            $end = $after + 1; // <!-->
            $closed = true;
            $content = '';
            $delimStart = $after;
        } elseif ($after + 1 < $this->n && $this->s[$after] === '-' && $this->s[$after + 1] === '>') {
            $end = $after + 2; // <!--->
            $closed = true;
            $content = '';
            $delimStart = $after;
        } else {
            $end = $this->n;
            $delimStart = $this->n;
            for ($j = $after; $j < $this->n; $j++) {
                if (substr($this->s, $j, 3) === '-->') {
                    $end = $j + 3;
                    $delimStart = $j;
                    $delimLen = 3;
                    $closed = true;
                    break;
                }
                if (substr($this->s, $j, 4) === '--!>') {
                    $end = $j + 4;
                    $delimStart = $j;
                    $delimLen = 4;
                    $closed = true;
                    break;
                }
            }
            $content = substr($this->s, $after, $delimStart - $after);
        }

        $isStatement = $this->firstNonWs($content) === '@';

        // §6.2: </noscript in an ordinary comment inside an open <noscript>.
        // Statement comments are not output, so they are exempt.
        if (!$isStatement && $this->noscriptOpen()) {
            $off = $this->findNoscriptEnd($after, $delimStart);
            if ($off >= 0) {
                $this->err('syntax-error', $off, '</noscript inside a comment in <noscript>');
            }
        }

        // A statement comment directly after a "<" could turn it into a tag (§5.3).
        if ($isStatement && $start > 0 && $this->s[$start - 1] === '<') {
            $this->err('syntax-error', $start, 'statement comment directly after "<"');
        }

        if (!$closed) {
            if ($isStatement) {
                $this->abort('syntax-error', $start, 'unclosed statement comment');
                return;
            }
            $this->unclosedCommentOff = $start;
            $this->tokens[] = ['kind' => 'comment', 'start' => $start, 'end' => $this->n, 'statement' => false];
            $this->outputSeen = true;
            $this->i = $this->n;
            return;
        }

        if ($isStatement) {
            $atOffset = $after + $this->firstNonWsIndex($content);
            $info = $this->statementComment($content, $after, $atOffset, $delimStart);
            [$uStart, $uEnd] = $this->unit($start, $end);
            $this->tokens[] = [
                'kind' => 'comment', 'start' => $start, 'end' => $end,
                'statement' => true, 'unitStart' => $uStart, 'unitEnd' => $uEnd,
                'stmt' => $info['stmt'], 'stmtContentStart' => $info['contentStart'],
                'stmtContentEnd' => $info['contentEnd'], 'atOffset' => $atOffset,
            ];
        } else {
            $this->tokens[] = ['kind' => 'comment', 'start' => $start, 'end' => $end, 'statement' => false];
            $this->outputSeen = true;
        }
        $this->i = $end;
    }

    private function firstNonWs(string $content): string
    {
        $idx = $this->firstNonWsIndex($content);
        return $idx < strlen($content) ? $content[$idx] : '';
    }

    private function firstNonWsIndex(string $content): int
    {
        $n = strlen($content);
        for ($j = 0; $j < $n; $j++) {
            if (!self::stmtWs($content[$j])) {
                return $j;
            }
        }
        return $n;
    }

    /**
     * The unit of a construct (§5.2 whitespace "unit" rule). Returns
     * [unitStart, unitEnd, wholeLine]; wholeLine is true when the whole-line
     * rule applied, even if the widened range happens to equal [start, end)
     * (an element alone on the last line, with no line ending after it).
     *
     * @return array{0: int, 1: int, 2: bool}
     */
    public function unit(int $start, int $end): array
    {
        // The start of the line containing $start, via a binary search over the
        // precomputed line starts (Source). Copying the prefix (substr) or scanning
        // back with strrpos was O(n^2) over many nested elements (review K).
        $lineStart = $this->src->lineStartOf($start);
        for ($j = $lineStart; $j < $start; $j++) {
            if ($this->s[$j] !== ' ' && $this->s[$j] !== "\t") {
                return [$start, $end, false];
            }
        }
        $p = $end;
        while ($p < $this->n && ($this->s[$p] === ' ' || $this->s[$p] === "\t")) {
            $p++;
        }
        if ($p >= $this->n) {
            return [$lineStart, $this->n, true];
        }
        if ($this->s[$p] === "\n") {
            return [$lineStart, $p + 1, true];
        }
        if ($this->s[$p] === "\r" && $p + 1 < $this->n && $this->s[$p + 1] === "\n") {
            return [$lineStart, $p + 2, true];
        }
        return [$start, $end, false];
    }

    /**
     * Identify a statement comment (§5.3) and capture its argument region. The
     * declaration/expression content is parsed later (TreeBuilder) with the right
     * scope; here only the statement name, its place, and the region are decided.
     * Returns ['stmt' => name, 'contentStart' => off, 'contentEnd' => off].
     *
     * @return array{stmt: string, contentStart: int, contentEnd: int}
     */
    private function statementComment(string $content, int $contentStart, int $atOffset, int $delimStart): array
    {
        // The @ must be followed directly by a statement name, read as a whole
        // word (§5.3, §5.4), so @props1 / @props_x are unknown statements.
        $j = $atOffset + 1 - $contentStart; // index into content after '@'
        $nameStart = $j;
        $cn = strlen($content);
        while ($j < $cn && $this->identChar($content[$j])) {
            $j++;
        }
        $name = substr($content, $nameStart, $j - $nameStart);
        $nameEndOff = $contentStart + $j;
        $info = ['stmt' => 'unknown', 'contentStart' => $nameEndOff, 'contentEnd' => $delimStart];
        if ($name === 'props') {
            // @props is invalid after output or @assign, or repeated (§5.3).
            if ($this->propsSeen || $this->outputSeen || $this->assignSeen) {
                $this->err('invalid-props', $atOffset, '@props after output/@assign or repeated');
            }
            if (!$this->propsSeen) {
                $this->props = ['offset' => $atOffset, 'contentStart' => $nameEndOff, 'contentEnd' => $delimStart];
                $this->propsSeen = true;
            }
            $info['stmt'] = 'props';
        } elseif ($name === 'assign') {
            $this->assignSeen = true;
            $info['stmt'] = 'assign';
        } elseif ($name === 'layout') {
            // @layout is invalid after output or repeated (§5.3). @props/@assign
            // before it are allowed (they produce no output).
            if ($this->layoutSeen || $this->outputSeen) {
                $this->err('invalid-layout', $atOffset, '@layout after output or repeated');
            }
            $this->layoutSeen = true;
            $info['stmt'] = 'layout';
        } else {
            $this->err('syntax-error', $atOffset, 'unknown statement @' . $name);
        }
        return $info;
    }

    /** Skip statement-comment whitespace (§5.3: no form feed) in [$pos, $end). */
    private function skipWsAt(int $pos, int $end): int
    {
        while ($pos < $end && self::stmtWs($this->s[$pos])) {
            $pos++;
        }
        return $pos;
    }

    private function identStart(string $c): bool
    {
        return self::letter($c) || $c === '_';
    }

    private function identChar(string $c): bool
    {
        return self::letter($c) || $c === '_' || ($c >= '0' && $c <= '9');
    }

    public static function reserved(string $word): bool
    {
        return in_array($word, ['true', 'false', 'nil', 'empty', 'and', 'or', 'not', 'contains', 'in'], true);
    }

    // ---- Tags -------------------------------------------------------------

    private function endTag(): void
    {
        $start = $this->i;
        $this->i += 2; // </
        if ($this->i >= $this->n || !self::letter($this->s[$this->i])) {
            $this->abort('syntax-error', $start, '</ not followed by a letter');
            return;
        }
        $nameStart = $this->i;
        while ($this->i < $this->n && !self::ws($this->s[$this->i])
            && $this->s[$this->i] !== '/' && $this->s[$this->i] !== '>') {
            if ($this->s[$this->i] === '{' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
                $this->abort('invalid-interpolation', $this->i, '{{ }} in an end tag name');
                return;
            }
            $this->i++;
        }
        $name = substr($this->s, $nameStart, $this->i - $nameStart);
        while ($this->i < $this->n && self::ws($this->s[$this->i])) {
            $this->i++;
        }
        if ($this->i >= $this->n) {
            $this->abort('syntax-error', $start, 'unclosed end tag');
            return;
        }
        if ($this->s[$this->i] === '{' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
            $this->abort('invalid-interpolation', $this->i, '{{ }} in an end tag');
            return;
        }
        if ($this->s[$this->i] !== '>') {
            $this->abort('syntax-error', $this->i, 'only whitespace is allowed before ">" in an end tag');
            return;
        }
        $this->i++;
        $this->tokens[] = ['kind' => 'end', 'name' => $name, 'start' => $start, 'end' => $this->i];
        $this->outputSeen = true;
        $this->popTo(strtolower($name));
    }

    private function startTag(): void
    {
        $start = $this->i;
        $this->i++; // < letter
        $nameStart = $this->i;
        while ($this->i < $this->n && !self::ws($this->s[$this->i])
            && $this->s[$this->i] !== '/' && $this->s[$this->i] !== '>') {
            if ($this->s[$this->i] === '{' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
                $this->err('invalid-interpolation', $this->i, '{{ }} in a tag name');
                $this->aborted = true;
                $this->breakOff = true;
                $this->tokens[] = ['kind' => 'start', 'name' => substr($this->s, $nameStart, $this->i - $nameStart),
                    'lname' => '', 'start' => $start, 'end' => $this->i, 'attrs' => [], 'interps' => [],
                    'selfClose' => false, 'void' => false, 'special' => null, 'readable' => false, 'slashOff' => -1];
                return;
            }
            $this->i++;
        }
        $name = substr($this->s, $nameStart, $this->i - $nameStart);
        $nameEnd = $this->i;
        $lname = strtolower($name);

        $attrs = [];
        $interps = [];
        $lastSlash = -1;
        $selfClose = false;
        $readable = false;
        // A tag syntax error stops the tag, but the expressions in attribute
        // values before it are still checked (§6.2), so the token is emitted
        // with the interpolations collected so far and §3 picks the earliest.
        try {
            while (true) {
                while ($this->i < $this->n && (self::ws($this->s[$this->i]) || $this->s[$this->i] === '/')) {
                    if ($this->s[$this->i] === '/') {
                        $lastSlash = $this->i;
                    }
                    $this->i++;
                }
                if ($this->i >= $this->n) {
                    $this->err('syntax-error', $start, 'unclosed start tag');
                    throw new TagAbort();
                }
                if ($this->s[$this->i] === '>') {
                    $selfClose = ($lastSlash === $this->i - 1);
                    $this->i++;
                    break;
                }
                $c = $this->s[$this->i];
                if ($c === '{' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
                    $this->err('invalid-interpolation', $this->i, '{{ }} between attributes');
                    throw new TagAbort();
                }
                if ($c === '=' || $c === '"' || $c === "'" || $c === '<') {
                    $this->err('syntax-error', $this->i, 'invalid attribute name start');
                    throw new TagAbort();
                }
                // Attribute name.
                $aNameStart = $this->i;
                while ($this->i < $this->n && !self::ws($this->s[$this->i])
                    && $this->s[$this->i] !== '/' && $this->s[$this->i] !== '>' && $this->s[$this->i] !== '=') {
                    $ch = $this->s[$this->i];
                    if ($ch === '{' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
                        $this->err('invalid-interpolation', $this->i, '{{ }} in an attribute name');
                        throw new TagAbort();
                    }
                    if ($ch === '"' || $ch === "'" || $ch === '<') {
                        $this->err('syntax-error', $this->i, 'invalid character in attribute name');
                        throw new TagAbort();
                    }
                    $this->i++;
                }
                $aName = substr($this->s, $aNameStart, $this->i - $aNameStart);
                $aNameEnd = $this->i;
                if ($this->unknownDirective($aName)) {
                    $this->err('unknown-directive', $aNameStart, 'unknown directive: ' . $aName);
                }
                // Optional '=' and value, with whitespace around the '='.
                while ($this->i < $this->n && self::ws($this->s[$this->i])) {
                    $this->i++;
                }
                $hasEquals = false;
                $equalsOff = -1;
                $valueStart = -1;
                $valueEnd = -1;
                $quote = '';
                $collectValue = null;
                if ($this->i < $this->n && $this->s[$this->i] === '=') {
                    $hasEquals = true;
                    $equalsOff = $this->i;
                    $this->i++;
                    while ($this->i < $this->n && self::ws($this->s[$this->i])) {
                        $this->i++;
                    }
                    if ($this->i >= $this->n) {
                        $this->err('syntax-error', $start, 'unclosed attribute value');
                        throw new TagAbort();
                    }
                    $ch = $this->s[$this->i];
                    if ($ch === '"' || $ch === "'") {
                        $quote = $ch;
                        $this->i++;
                        $valueStart = $this->i;
                        while ($this->i < $this->n && $this->s[$this->i] !== $quote) {
                            $this->i++;
                        }
                        if ($this->i >= $this->n) {
                            $this->err('syntax-error', $start, 'unclosed quoted attribute value');
                            throw new TagAbort();
                        }
                        $valueEnd = $this->i;
                        $this->i++;
                        // Directive values are expressions, not interpolation
                        // hosts (§5.2); their {{ }} check is in Directives.
                        if (!str_starts_with(strtolower($aName), 'data-zt-')) {
                            $collectValue = [$valueStart, $valueEnd, $aName];
                        }
                    } else {
                        $valueStart = $this->i;
                        if (self::ws($ch) || $ch === '>') {
                            $this->err('syntax-error', $this->i, 'empty unquoted attribute value');
                            $attrs[] = [
                                'name' => $aName, 'nameStart' => $aNameStart, 'nameEnd' => $aNameEnd,
                                'hasEquals' => $hasEquals, 'equalsOff' => $equalsOff,
                                'valueStart' => $valueStart, 'valueEnd' => $this->i, 'quote' => '',
                            ];
                            throw new TagAbort();
                        }
                        while ($this->i < $this->n && !self::ws($this->s[$this->i]) && $this->s[$this->i] !== '>') {
                            if ($this->s[$this->i] === '{' && $this->i + 1 < $this->n && $this->s[$this->i + 1] === '{') {
                                $this->err('invalid-interpolation', $this->i, '{{ }} in an unquoted attribute value');
                                // §6.2: a '<' already read in this unquoted value
                                // inside an open <noscript> is an earlier syntax-error
                                // than the {{ here (§3). No {{ }} fits in an unquoted
                                // value, so all of it is outside {{ }}.
                                if (!str_starts_with(strtolower($aName), 'data-zt-') && $this->noscriptOpen()) {
                                    $less = strpos($this->s, '<', $valueStart);
                                    if ($less !== false && $less < $this->i) {
                                        $this->err('syntax-error', $less, 'write &lt; for a < in an attribute inside <noscript>');
                                    }
                                }
                                // Keep the attribute metadata so the directive
                                // place/combination checks still run and can win
                                // by position (§3; review H2d/H2e). interpOff marks
                                // that the value broke at a {{: an unquoted directive
                                // value *with* {{ is not a "must be quoted" syntax-error
                                // but this invalid-interpolation (§5.2, §6.3; review L1).
                                $attrs[] = [
                                    'name' => $aName, 'nameStart' => $aNameStart, 'nameEnd' => $aNameEnd,
                                    'hasEquals' => $hasEquals, 'equalsOff' => $equalsOff,
                                    'valueStart' => $valueStart, 'valueEnd' => $this->i, 'quote' => '',
                                    'interpOff' => $this->i,
                                ];
                                throw new TagAbort();
                            }
                            $this->i++;
                        }
                        $valueEnd = $this->i;
                    }
                }
                $attrs[] = [
                    'name' => $aName, 'nameStart' => $aNameStart, 'nameEnd' => $aNameEnd,
                    'hasEquals' => $hasEquals, 'equalsOff' => $equalsOff,
                    'valueStart' => $valueStart, 'valueEnd' => $valueEnd,
                    'quote' => $quote,
                ];
                // Collect after the attribute is recorded, so a broken value
                // still leaves its metadata for the §8 checks (review F2/A2).
                // A broken interpolation does not abort the tag itself (A1e).
                $interpBase = count($interps);
                if ($collectValue !== null) {
                    $this->collectValueInterps($collectValue[0], $collectValue[1], $collectValue[2], $interps);
                }
                // §6.2: in an attribute value inside an open <noscript>, any '<'
                // outside {{ }} is a syntax-error: a printed value could complete
                // the </noscript end tag (title="</{{ x }}"). Inside {{ }} nothing
                // is checked. Directive values are not output, so they are exempt.
                if ($hasEquals && $valueStart >= 0 && $valueEnd > $valueStart
                    && !str_starts_with(strtolower($aName), 'data-zt-') && $this->noscriptOpen()) {
                    $off = $this->findLessOutsideInterps($valueStart, $valueEnd, array_slice($interps, $interpBase));
                    if ($off >= 0) {
                        $this->err('syntax-error', $off, 'write &lt; for a < in an attribute inside <noscript>');
                    }
                }
            }
            $readable = true;
        } catch (TagAbort) {
            $this->aborted = true;
            $this->breakOff = true;
        }
        $end = $this->i;

        // Special-content elements (§6.2).
        $special = null;
        if (in_array($lname, self::RAW_TEXT, true)) {
            $special = 'raw';
        } elseif (in_array($lname, self::TEXT_ONLY, true)) {
            $special = 'text';
        }
        // A special element (§6.2) or a <noscript> may not self-close: `/` directly
        // before `>` is a syntax-error at that `/`, everywhere. The tag breaks a
        // rule for tags, so the EOF unclosed-element check is suppressed (§5.2;
        // review PHP-9) and the error at the `/` stands.
        if (($special !== null || $lname === 'noscript') && $selfClose) {
            $this->err('syntax-error', $lastSlash, $lname === 'noscript'
                ? 'noscript cannot self-close' : 'a special element cannot self-close');
            $this->aborted = true;
            $this->breakOff = true;
        }

        $this->tokens[] = [
            'kind' => 'start', 'name' => $name, 'nameEnd' => $nameEnd, 'lname' => $lname,
            'start' => $start, 'end' => $end,
            'attrs' => $attrs, 'interps' => $interps, 'selfClose' => $selfClose,
            'void' => in_array($lname, self::VOID, true), 'special' => $special, 'readable' => $readable,
            'slashOff' => $lastSlash,
            // Ancestors at this start tag, for the §5.7/§6.2 moved-markup place rules.
            'inNoscript' => $this->noscriptOpen(), 'inSvgMath' => $this->inSvgMath(),
            'inSvgMathAny' => $this->anySvgMathOpen(),
        ];
        $this->outputSeen = true;
        // The open-element stack uses the same self-close rule as the tree builder
        // (§5.2): `/` only closes the element in SVG/MathML, never for template,
        // foreignObject, noscript or special elements. Otherwise a `<div/>` would
        // look closed here and an end tag could pop a noscript/svg around it,
        // turning off the §6.2 checks (review PHP-2).
        $closesItself = $selfClose && self::selfClosesIn($lname, $this->inSvgMath());
        if ($readable && !$closesItself && !in_array($lname, self::VOID, true)) {
            $this->pushOpen($lname);
        }

        if ($special !== null && !$this->aborted) {
            $jsonScript = false;
            if ($lname === 'script') {
                foreach ($attrs as $a) {
                    $l = strtolower($a['name']);
                    if ($l === 'data-zt-json' || $l === 'data-zt-json-merge') {
                        $jsonScript = true;
                        break;
                    }
                }
            }
            $startIdx = count($this->tokens) - 1;
            $se = $this->specialContent($lname, $special, $start, $end, $jsonScript);
            $this->tokens[$startIdx]['specialEnd'] = $se;
        }
    }

    /** An attribute name starting with data-zt- that §5.2 does not define. */
    private function unknownDirective(string $name): bool
    {
        $lower = strtolower($name);
        if (!str_starts_with($lower, 'data-zt-')) {
            return false;
        }
        if (str_starts_with($lower, 'data-zt-bind:')) {
            return false;
        }
        return !in_array($lower, ['data-zt-if', 'data-zt-elsif', 'data-zt-else', 'data-zt-unless',
            'data-zt-for', 'data-zt-class', 'data-zt-html', 'data-zt-fragment', 'data-zt-snippet',
            'data-zt-render', 'data-zt-slot', 'data-zt-fill', 'data-zt-json', 'data-zt-json-merge',
            'data-zt-once', 'data-zt-push', 'data-zt-stack'], true);
    }

    /** Find {{ }} inside a quoted attribute value (§6.3 allows them there). */
    private function collectValueInterps(int $start, int $end, string $attrName, array &$interps): bool
    {
        $j = $start;
        while ($j < $end) {
            if ($this->s[$j] === '{' && $j + 1 < $end && $this->s[$j + 1] === '{') {
                [$tok, $next, $ok] = $this->scanInterp($j, $end, $attrName);
                if (!$ok) {
                    // An unclosed interpolation in a complete quoted value is an
                    // expression error, not a tag-syntax error: keep the partial
                    // token for the §8 checks and let the tag parse on, so an
                    // unclosed tag is still reported at its '<' (§6.2; review A1e).
                    if ($tok !== null) {
                        $interps[] = $tok;
                    }
                    return false;
                }
                $interps[] = $tok;
                $j = $next;
                continue;
            }
            $j++;
        }
        return true;
    }

    private function specialContent(string $lname, string $kind, int $tagStart, int $contentStart, bool $jsonScript = false): int
    {
        $endTagStart = $this->findSpecialEnd($lname, $contentStart);
        if ($endTagStart < 0) {
            $this->abort('syntax-error', $tagStart, 'special element without a matching end tag');
            return -1;
        }
        // §6.2: </noscript in special content inside an open <noscript> would end
        // the element in a browser (with JavaScript on its content is raw text).
        if ($this->noscriptOpen()) {
            $off = $this->findNoscriptEnd($contentStart, $endTagStart);
            if ($off >= 0) {
                $this->err('syntax-error', $off, '</noscript inside special content in <noscript>');
            }
        }
        if ($kind === 'raw') {
            $bad = false;
            // §6.2: in <svg>/<math> the raw text elements are not special, so a
            // browser reads their content as real tags: any markup start is an
            // error. This holds anywhere inside an open svg or math, also in a
            // foreignObject (anySvgMathOpen, not the self-close context). A JSON
            // script's body is otherwise checked by the §7.2 parser, which finds the
            // earliest of the JSON mistakes and the {{ / <!-- errors.
            $svgMath = $this->anySvgMathOpen();
            if ($svgMath || !$jsonScript) {
                for ($j = $contentStart; $j < $endTagStart; $j++) {
                    if ($svgMath && $this->markupStart($j)) {
                        $this->err('syntax-error', $j, 'markup inside raw text in <svg>/<math>');
                        $bad = true;
                        break;
                    }
                    if (!$jsonScript) {
                        if (substr($this->s, $j, 4) === '<!--') {
                            $this->err('syntax-error', $j, '<!-- inside raw text');
                            $bad = true;
                            break;
                        }
                        if ($this->s[$j] === '{' && $j + 1 < $endTagStart && $this->s[$j + 1] === '{') {
                            $this->err('invalid-interpolation', $j, '{{ }} inside raw text');
                            $bad = true;
                            break;
                        }
                    }
                }
            }
            if (!$bad && $endTagStart > $contentStart) {
                $this->tokens[] = ['kind' => 'text', 'start' => $contentStart, 'end' => $endTagStart,
                    'parts' => [['kind' => 'raw', 'start' => $contentStart, 'end' => $endTagStart]]];
            }
        } else {
            // Text-only: markup inside is an error; {{ }} is allowed.
            $j = $contentStart;
            $rawStart = $contentStart;
            $parts = [];
            while ($j < $endTagStart) {
                if ($this->markupStart($j)) {
                    // Emit the parts collected so far so an earlier interpolation
                    // error is still reported and can win by position (§3; H1).
                    if ($j > $rawStart) {
                        $parts[] = ['kind' => 'raw', 'start' => $rawStart, 'end' => $j];
                    }
                    $this->err('syntax-error', $j, 'markup inside a text-only element');
                    break;
                }
                if ($this->s[$j] === '{' && $j + 1 < $endTagStart && $this->s[$j + 1] === '{') {
                    if ($j > 0 && $this->s[$j - 1] === '<') {
                        $this->err('invalid-interpolation', $j, '{{ }} directly after a text "<"');
                    }
                    if ($j > $rawStart) {
                        $parts[] = ['kind' => 'raw', 'start' => $rawStart, 'end' => $j];
                    }
                    // Markup ends the text even inside {{ }} (§6.1, §6.2; review
                    // H1): the interpolation region stops at the next markup start,
                    // so a `<b` before the }} leaves the {{ unclosed.
                    $regionEnd = $endTagStart;
                    for ($k = $j; $k < $endTagStart; $k++) {
                        if ($this->markupStart($k)) {
                            $regionEnd = $k;
                            break;
                        }
                    }
                    [$tok, $next, $ok] = $this->scanInterp($j, $regionEnd, null);
                    if (!$ok) {
                        if ($tok !== null) {
                            $parts[] = $tok;
                        }
                        break;
                    }
                    $parts[] = $tok;
                    $j = $next;
                    $rawStart = $next;
                    continue;
                }
                $j++;
            }
            if ($j >= $endTagStart && $rawStart < $endTagStart) {
                $parts[] = ['kind' => 'raw', 'start' => $rawStart, 'end' => $endTagStart];
            }
            if ($parts !== []) {
                $this->tokens[] = ['kind' => 'text', 'start' => $contentStart, 'end' => $endTagStart, 'parts' => $parts];
            }
        }
        // A content error does not make the tags after the element unknown: the
        // special element has its end tag, so consume it and keep scanning to the
        // end of the file (§5.2, §3; review J1). The earliest error still wins.
        $this->i = $endTagStart;
        $this->endTag();
        return $endTagStart;
    }

    /** First </name (ASCII case-insensitive) followed by whitespace, / or >. */
    private function findSpecialEnd(string $lname, int $from): int
    {
        for ($j = $from; $j + 1 < $this->n; $j++) {
            if ($this->s[$j] !== '<' || $this->s[$j + 1] !== '/') {
                continue;
            }
            $k = $j + 2;
            $nameStart = $k;
            while ($k < $this->n && !self::ws($this->s[$k]) && $this->s[$k] !== '/' && $this->s[$k] !== '>') {
                $k++;
            }
            if ($k >= $this->n) {
                continue;
            }
            $name = strtolower(substr($this->s, $nameStart, $k - $nameStart));
            if ($name === $lname) {
                return $j;
            }
        }
        return -1;
    }
}

/** Internal: unwinds start-tag parsing after a recorded syntax error. */
final class TagAbort extends \Exception
{
}
