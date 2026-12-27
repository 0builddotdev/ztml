<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Expressions (§5.4): a lexer over the decoded interpolation characters and a
 * recursive-descent parser, one method per grammar rule. The parser records
 * compile errors with their original-template offsets (so §3 can report the
 * earliest) and checks declarations, filter names and arity as it goes.
 *
 * AST nodes are arrays with a 'kind' and an 'off' (original byte offset).
 */
final class Expr
{
    private array $tokens;
    private int $pos = 0;
    /** @var list<array{code: string, offset: int, message: string}> */
    private array $errors = [];
    /** When set, variable declarations are exactly these names (used for @props
     *  defaults, which see only the names before them; §5.3). */
    private ?array $scopeOverride = null;
    /** Open `(`, `[`, `{` and `not` nesting (§5.4): at most 100 inside each other. */
    private int $depth = 0;

    /**
     * @param list<string> $chars decoded code points
     * @param list<int> $offsets original byte offset of each code point
     * @param int $exprEnd original offset just past the expression text
     * @param array<string, int> $decls the declared names, each with the offset
     *     from which on it is declared (§5.2 scope, §5.3); see declare().
     * @param int $decodeErrorOff offset of the first decode error already found
     *     in the interpolation (e.g. an unsupported reference), or -1. A filter
     *     whose arguments contain that error does not report its name/arity note,
     *     so the earlier argument error is reported (§5.4; review H4).
     * @param list<string> $appKeys the registered keys of $app (§4.7).
     * @param list<string> $hostFilters enabled host filter names (§10).
     */
    public function __construct(
        private readonly array $chars,
        private readonly array $offsets,
        private readonly int $exprEnd,
        private readonly array $decls,
        private readonly int $decodeErrorOff = -1,
        private readonly array $appKeys = [],
        private readonly array $hostFilters = [],
    ) {
        $this->tokens = $this->lex();
    }

    /** @return array{node: array, errors: list<array>, startOff: int} */
    public function parse(): array
    {
        $startOff = $this->tokens[0]['off'];
        try {
            $node = $this->parsePipe();
            if ($this->peek()['kind'] !== 'eof') {
                $this->syntax($this->peek()['off'], 'unexpected token after expression');
            }
        } catch (ParseAbort) {
            $node = ['kind' => 'poison', 'off' => $this->exprEnd];
        }
        return ['node' => $node, 'errors' => $this->errors, 'startOff' => $startOff];
    }

    private function syntax(int $off, string $message): never
    {
        $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => $message];
        throw new ParseAbort();
    }

    private function note(string $code, int $off, string $message): void
    {
        $this->errors[] = ['code' => $code, 'offset' => $off, 'message' => $message];
    }

    /**
     * Open one nesting level (§5.4): a `(`, `[`, `{` or `not` open inside each
     * other. At most 100 may be open; the 101st is a syntax-error at its first
     * character. Checking while parsing also keeps very deep input from exhausting
     * the PHP stack (review PHP-11).
     */
    private function openNest(int $off): void
    {
        $this->depth++;
        if ($this->depth > 100) {
            $this->syntax($off, 'expression nested too deeply (limit 100)');
        }
    }

    // ---- Lexer ------------------------------------------------------------

    private function lex(): array
    {
        $tokens = [];
        $n = count($this->chars);
        $i = 0;
        while ($i < $n) {
            $c = $this->chars[$i];
            $off = $this->offsets[$i];
            if ($c === ' ' || $c === "\t" || $c === "\r" || $c === "\n") {
                $i++;
                continue;
            }
            if ($c === '"' || $c === "'") {
                [$tok, $i] = $this->lexString($i);
                $tokens[] = $tok;
                continue;
            }
            if (($c >= '0' && $c <= '9') || $c === '-') {
                [$tok, $i] = $this->lexNumber($i);
                $tokens[] = $tok;
                continue;
            }
            if (self::identStart($c)) {
                $j = $i;
                while ($j < $n && self::identChar($this->chars[$j])) {
                    $j++;
                }
                $tokens[] = ['kind' => 'word', 'value' => implode('', array_slice($this->chars, $i, $j - $i)), 'off' => $off];
                $i = $j;
                continue;
            }
            if ($c === '$') {
                // $app (§4.7, §5.4): '$' followed directly by the whole word 'app'.
                // Any other '$' outside a string is a syntax-error at the '$'.
                $j = $i + 1;
                while ($j < $n && self::identChar($this->chars[$j])) {
                    $j++;
                }
                $word = implode('', array_slice($this->chars, $i + 1, $j - $i - 1));
                if ($word === 'app') {
                    $tokens[] = ['kind' => 'app', 'value' => '$app', 'off' => $off];
                } else {
                    $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'only $app is allowed'];
                    $tokens[] = ['kind' => 'bad', 'value' => '$', 'off' => $off];
                }
                $i = $j;
                continue;
            }
            // Operators, longest first.
            $two = $c . ($i + 1 < $n ? $this->chars[$i + 1] : '');
            if (in_array($two, ['==', '!=', '<=', '>=', '..'], true)) {
                $tokens[] = ['kind' => $two, 'value' => $two, 'off' => $off];
                $i += 2;
                continue;
            }
            if (in_array($c, ['<', '>', '.', '[', ']', '(', ')', '{', '}', ':', ',', '|', '?', '='], true)) {
                $tokens[] = ['kind' => $c, 'value' => $c, 'off' => $off];
                $i++;
                continue;
            }
            $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'unexpected character in expression'];
            $tokens[] = ['kind' => 'bad', 'value' => $c, 'off' => $off];
            $i++;
        }
        $tokens[] = ['kind' => 'eof', 'value' => '', 'off' => $this->exprEnd];
        return $tokens;
    }

    private static function identStart(string $c): bool
    {
        return ($c >= 'A' && $c <= 'Z') || ($c >= 'a' && $c <= 'z') || $c === '_';
    }

    private static function identChar(string $c): bool
    {
        return self::identStart($c) || ($c >= '0' && $c <= '9');
    }

    /** @return array{0: array, 1: int} */
    private function lexString(int $start): array
    {
        $n = count($this->chars);
        $quote = $this->chars[$start];
        $off = $this->offsets[$start];
        $i = $start + 1;
        $value = '';
        $bad = false;
        while ($i < $n) {
            $c = $this->chars[$i];
            if ($c === $quote) {
                $i++;
                if ($bad) {
                    return [['kind' => 'bad', 'value' => '', 'off' => $off], $i];
                }
                return [['kind' => 'string', 'value' => $value, 'off' => $off], $i];
            }
            if ($c === "\r" || $c === "\n") {
                $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'unclosed string (line break)'];
                $bad = true;
                $i++;
                continue;
            }
            if ($c === '\\') {
                $i++;
                if ($i >= $n) {
                    $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'unclosed string'];
                    return [['kind' => 'bad', 'value' => '', 'off' => $off], $i];
                }
                $e = $this->chars[$i];
                $mapped = match ($e) {
                    '\\' => '\\', '"' => '"', "'" => "'", 'n' => "\n", 'r' => "\r", 't' => "\t",
                    default => null,
                };
                if ($mapped === null) {
                    $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'invalid string escape \\' . $e];
                    $bad = true;
                } else {
                    $value .= $mapped;
                }
                $i++;
                continue;
            }
            $value .= $c;
            $i++;
        }
        $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'unclosed string'];
        return [['kind' => 'bad', 'value' => '', 'off' => $off], $i];
    }

    /** @return array{0: array, 1: int} */
    private function lexNumber(int $start): array
    {
        $n = count($this->chars);
        $off = $this->offsets[$start];
        $i = $start;
        $bad = false;
        if ($this->chars[$i] === '-') {
            $i++;
        }
        $intStart = $i;
        if ($i >= $n || !self::isDigit($this->chars[$i])) {
            $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => '"-" not followed by a digit'];
            return [['kind' => 'bad', 'value' => '', 'off' => $off], $i];
        }
        if ($this->chars[$i] === '0') {
            $i++;
            if ($i < $n && self::isDigit($this->chars[$i])) {
                $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'leading zero in number'];
                $bad = true;
            }
        }
        while ($i < $n && self::isDigit($this->chars[$i])) {
            $i++;
        }
        // Fraction: '.' only belongs to the number when a digit follows.
        if ($i + 1 < $n && $this->chars[$i] === '.' && self::isDigit($this->chars[$i + 1])) {
            $i++;
            while ($i < $n && self::isDigit($this->chars[$i])) {
                $i++;
            }
        }
        // Exponent.
        if ($i < $n && ($this->chars[$i] === 'e' || $this->chars[$i] === 'E')) {
            $i++;
            if ($i < $n && ($this->chars[$i] === '+' || $this->chars[$i] === '-')) {
                $i++;
            }
            if ($i >= $n || !self::isDigit($this->chars[$i])) {
                $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'incomplete exponent'];
                $bad = true;
            }
            while ($i < $n && self::isDigit($this->chars[$i])) {
                $i++;
            }
        }
        $text = implode('', array_slice($this->chars, $start, $i - $start));
        if (!$bad) {
            $value = (float) $text;
            if (!is_finite($value)) {
                $this->errors[] = ['code' => 'syntax-error', 'offset' => $off, 'message' => 'number overflows a double'];
                $bad = true;
            }
        }
        if ($bad) {
            return [['kind' => 'bad', 'value' => '', 'off' => $off], $i];
        }
        return [['kind' => 'number', 'value' => (float) $text, 'off' => $off], $i];
    }

    private static function isDigit(string $c): bool
    {
        return $c >= '0' && $c <= '9';
    }

    // ---- Parser helpers ---------------------------------------------------

    private function peek(): array
    {
        return $this->tokens[$this->pos];
    }

    private function advance(): array
    {
        return $this->tokens[$this->pos++];
    }

    private function isOp(string $kind): bool
    {
        return $this->peek()['kind'] === $kind;
    }

    private function isWord(string $word): bool
    {
        $t = $this->peek();
        return $t['kind'] === 'word' && $t['value'] === $word;
    }

    private function expect(string $kind): array
    {
        $t = $this->peek();
        if ($t['kind'] !== $kind) {
            $this->syntax($t['off'], 'expected ' . $kind);
        }
        return $this->advance();
    }

    private function declared(string $name, int $off): bool
    {
        if ($this->scopeOverride !== null) {
            return in_array($name, $this->scopeOverride, true);
        }
        return $off >= ($this->decls[$name] ?? PHP_INT_MAX);
    }

    /**
     * Declare names from an offset on.
     *
     * @param array<string, int> $decls
     * @param list<string> $names
     */
    public static function declare(array &$decls, array $names, int $from): void
    {
        foreach ($names as $name) {
            $decls[$name] = min($from, $decls[$name] ?? $from);
        }
    }

    /**
     * Parse a `data-zt-for` clause (§5.2 Loops). The loop variable must be an
     * identifier other than `forloop`; the collection and the limit/offset
     * expressions use the enclosing scope. Errors are collected with offsets.
     *
     * @return array{var: ?string, varOff: int, inOff: int, inSeen: bool,
     *     collection: ?array, collOff: int, params: list<array>, reversed: bool,
     *     errors: list<array>}
     */
    public function parseForClause(): array
    {
        $var = null;
        $varOff = 0;
        $inOff = 0;
        $inSeen = false;
        $collection = null;
        $collOff = $this->exprEnd;
        $params = [];
        $reversed = false;
        try {
            $t = $this->peek();
            if ($t['kind'] !== 'word') {
                $this->syntax($t['off'], 'expected a loop variable');
            }
            $var = $t['value'];
            $varOff = $t['off'];
            if ($var === 'forloop') {
                $this->syntax($varOff, 'the loop variable cannot be forloop');
            }
            if (Scanner::reserved($var)) {
                $this->syntax($varOff, 'reserved word as loop variable: ' . $var);
            }
            $this->advance();
            if (!$this->isWord('in')) {
                $this->syntax($this->peek()['off'], 'expected "in" in for clause');
            }
            $inOff = $this->advance()['off'];
            $inSeen = true; // the loop variable is declared from here (§5.2 Scope)
            $collOff = $this->peek()['off'];
            $collection = $this->parsePipe();
            $seen = [];
            while ($this->peek()['kind'] !== 'eof') {
                $t = $this->peek();
                if ($t['kind'] === 'word' && $t['value'] === 'reversed') {
                    if (isset($seen['reversed'])) {
                        $this->syntax($t['off'], 'repeated reversed');
                    }
                    $seen['reversed'] = true;
                    $reversed = true;
                    $this->advance();
                } elseif ($t['kind'] === 'word' && ($t['value'] === 'limit' || $t['value'] === 'offset')) {
                    $kw = $t['value'];
                    if (isset($seen[$kw])) {
                        $this->syntax($t['off'], 'repeated ' . $kw);
                    }
                    $seen[$kw] = true;
                    $this->advance();
                    $this->expect(':');
                    $paramOff = $this->peek()['off'];
                    $expr = $this->parseNoPipe();
                    $params[] = ['kind' => $kw, 'expr' => $expr, 'off' => $paramOff];
                } else {
                    $this->syntax($t['off'], 'unexpected token in for clause');
                }
            }
        } catch (ParseAbort) {
            // errors already recorded
        }
        return ['var' => $var, 'varOff' => $varOff, 'inOff' => $inOff, 'inSeen' => $inSeen,
            'collection' => $collection, 'collOff' => $collOff,
            'params' => $params, 'reversed' => $reversed, 'errors' => $this->errors];
    }

    // ---- Statement-comment lists (§5.3) ------------------------------------

    /**
     * Parse the @props declaration list: declaration { "," declaration }, where
     * declaration = identifier [ ":" no_pipe_expr ]. Each default sees only the
     * names before it (and $app), not its own name or later ones (§5.3). Returns
     * the declarations (name, offset, default node or null), all names, errors.
     *
     * @return array{decls: list<array>, names: list<string>, errors: list<array>}
     */
    public function parseProps(): array
    {
        $decls = [];
        $names = [];
        $earlier = [];
        try {
            while (true) {
                $t = $this->peek();
                if ($t['kind'] !== 'word') {
                    $this->syntax($t['off'], 'expected a name in @props');
                }
                $name = $t['value'];
                $nameOff = $t['off'];
                if (Scanner::reserved($name)) {
                    $this->syntax($nameOff, 'reserved word in @props: ' . $name);
                }
                if (in_array($name, $names, true)) {
                    $this->note('duplicate-declaration', $nameOff, 'duplicate name in @props: ' . $name);
                }
                $names[] = $name;
                $this->advance();
                $default = null;
                if ($this->isOp(':')) {
                    $this->advance();
                    $this->scopeOverride = $earlier; // only the names before this one
                    $default = $this->parseNoPipe();
                    $this->scopeOverride = null;
                }
                $decls[] = ['name' => $name, 'off' => $nameOff, 'default' => $default];
                $earlier[] = $name;
                if ($this->isOp(',')) {
                    $this->advance();
                    continue;
                }
                break;
            }
            if ($this->peek()['kind'] !== 'eof') {
                $this->syntax($this->peek()['off'], 'expected "," or end of @props');
            }
        } catch (ParseAbort) {
            // errors already recorded
        }
        $this->scopeOverride = null;
        return ['decls' => $decls, 'names' => $names, 'errors' => $this->errors];
    }

    /**
     * Parse @assign name = expr (§5.3). The name is an identifier, not forloop and
     * not reserved; the expression is parsed in the enclosing scope (it does not
     * see the name being assigned). Returns name, nameOff, expr node, errors.
     *
     * @return array{name: ?string, nameOff: int, expr: ?array, errors: list<array>}
     */
    public function parseAssign(): array
    {
        $name = null;
        $nameOff = 0;
        $expr = null;
        try {
            $t = $this->peek();
            if ($t['kind'] !== 'word') {
                $this->syntax($t['off'], 'expected a name in @assign');
            }
            $name = $t['value'];
            $nameOff = $t['off'];
            if ($name === 'forloop') {
                $this->syntax($nameOff, 'the assigned name cannot be forloop');
            }
            if (Scanner::reserved($name)) {
                $this->syntax($nameOff, 'reserved word in @assign: ' . $name);
            }
            $this->advance();
            if (!$this->isOp('=')) {
                $this->syntax($this->peek()['off'], 'expected "=" in @assign');
            }
            $this->advance();
            $expr = $this->parsePipe();
            if ($this->peek()['kind'] !== 'eof') {
                $this->syntax($this->peek()['off'], 'unexpected token after @assign');
            }
        } catch (ParseAbort) {
            // errors already recorded
        }
        return ['name' => $name, 'nameOff' => $nameOff, 'expr' => $expr, 'errors' => $this->errors];
    }

    // ---- Block argument lists (§5.6) ---------------------------------------

    /**
     * Parse the `{ "," identifier }` tail of a data-zt-fill value (§5.6). Fill
     * inputs are identifiers only — a ":" value is a syntax-error at the ":".
     *
     * @return array{inputs: list<array>, names: list<string>, errors: list<array>}
     */
    public function parseFillIdents(): array
    {
        $inputs = [];
        $names = [];
        try {
            while ($this->isOp(',')) {
                $this->advance();
                $t = $this->peek();
                if ($t['kind'] !== 'word') {
                    $this->syntax($t['off'], 'expected an input name');
                }
                $name = $t['value'];
                $nameOff = $t['off'];
                if (Scanner::reserved($name)) {
                    $this->syntax($nameOff, 'reserved word as input: ' . $name);
                }
                if (in_array($name, $names, true)) {
                    $this->note('duplicate-declaration', $nameOff, 'duplicate input: ' . $name);
                }
                $names[] = $name;
                $this->advance();
                if ($this->isOp(':')) {
                    $this->syntax($this->peek()['off'], 'a fill input takes no value');
                }
                $inputs[] = ['name' => $name, 'off' => $nameOff];
            }
            if ($this->peek()['kind'] !== 'eof') {
                $this->syntax($this->peek()['off'], 'unexpected token in fill inputs');
            }
        } catch (ParseAbort) {
            // errors already recorded
        }
        return ['inputs' => $inputs, 'names' => $names, 'errors' => $this->errors];
    }

    /**
     * Parse the `{ "," argument }` tail of a fragment/snippet/render value,
     * after the target name has been consumed. argument = identifier
     * [ ":" no_pipe_expr ]. For a snippet ($isSnippet) the value is a default
     * that sees only the inputs before it (§5.3); otherwise it is an in-place
     * value (fragment) or a passed input (render) compiled in this Expr's scope.
     * A shorthand name (no ":") stands for the same-named variable in that
     * scope for fragment/render, and is an input without a default for snippet.
     *
     * @return array{inputs: list<array>, names: list<string>, errors: list<array>}
     */
    public function parseBlockArgs(bool $isSnippet): array
    {
        $inputs = [];
        $names = [];
        $earlier = [];
        try {
            while ($this->isOp(',')) {
                $this->advance();
                $t = $this->peek();
                if ($t['kind'] !== 'word') {
                    $this->syntax($t['off'], 'expected an input name');
                }
                $name = $t['value'];
                $nameOff = $t['off'];
                if (Scanner::reserved($name)) {
                    $this->syntax($nameOff, 'reserved word as input: ' . $name);
                }
                if (in_array($name, $names, true)) {
                    $this->note('duplicate-declaration', $nameOff, 'duplicate input: ' . $name);
                }
                $names[] = $name;
                $this->advance();
                $expr = null;
                if ($this->isOp(':')) {
                    $this->advance();
                    if ($isSnippet) {
                        $this->scopeOverride = $earlier; // defaults see only earlier inputs
                    }
                    $expr = $this->parseNoPipe();
                    $this->scopeOverride = null;
                } elseif (!$isSnippet) {
                    // Shorthand: the same-named variable in the caller/outer scope.
                    if (!$this->declared($name, $nameOff)) {
                        $this->note('undeclared-variable', $nameOff, 'undeclared variable: ' . $name);
                    }
                    $expr = ['kind' => 'var', 'name' => $name, 'off' => $nameOff];
                }
                $inputs[] = ['name' => $name, 'off' => $nameOff, 'expr' => $expr];
                $earlier[] = $name;
            }
            if ($this->peek()['kind'] !== 'eof') {
                $this->syntax($this->peek()['off'], 'unexpected token in block inputs');
            }
        } catch (ParseAbort) {
            // errors already recorded
        }
        $this->scopeOverride = null;
        return ['inputs' => $inputs, 'names' => $names, 'errors' => $this->errors];
    }

    // ---- Grammar rules ----------------------------------------------------

    private function parsePipe(): array
    {
        $input = $this->parseOr();
        $filters = [];
        while ($this->isOp('|')) {
            $this->advance();
            $t = $this->peek();
            if ($t['kind'] !== 'word') {
                $this->syntax($t['off'], 'expected a filter name');
            }
            $name = $t['value'];
            $nameOff = $t['off'];
            $this->advance();
            $args = [];
            $argStartOff = -1;
            if ($this->isOp(':')) {
                $this->advance();
                $argStartOff = $this->peek()['off'];
                $args[] = $this->parseNoPipe();
                while ($this->isOp(',')) {
                    $this->advance();
                    $args[] = $this->parseNoPipe();
                }
            }
            // The filter name and arity are checked only once all arguments have
            // been parsed. If a decode error lies inside this filter's arguments,
            // that argument error is reported instead of the name/arity note
            // (§5.4; review H4/H5). A decode error elsewhere (input, or another
            // filter's arguments) does not suppress this filter's note.
            $argEndOff = $this->peek()['off'];
            $argDecodeError = $argStartOff >= 0
                && $this->decodeErrorOff >= $argStartOff && $this->decodeErrorOff < $argEndOff;
            if (!$argDecodeError) {
                if (!Filters::exists($name, $this->hostFilters)) {
                    $this->note('unknown-filter', $nameOff, 'unknown filter: ' . $name);
                } elseif (!Filters::accepts($name, count($args), $this->hostFilters)) {
                    $this->note('wrong-arity', $nameOff, 'wrong number of arguments for ' . $name);
                }
            }
            $filters[] = ['name' => $name, 'args' => $args, 'off' => $nameOff];
        }
        if ($filters === []) {
            return $input;
        }
        return ['kind' => 'pipe', 'input' => $input, 'filters' => $filters, 'off' => $input['off']];
    }

    private function parseNoPipe(): array
    {
        return $this->parseOr();
    }

    private function parseOr(): array
    {
        $left = $this->parseAnd();
        while ($this->isWord('or')) {
            $off = $this->advance()['off'];
            $right = $this->parseAnd();
            $left = ['kind' => 'logic', 'op' => 'or', 'left' => $left, 'right' => $right, 'off' => $off];
        }
        return $left;
    }

    private function parseAnd(): array
    {
        $left = $this->parseNot();
        while ($this->isWord('and')) {
            $off = $this->advance()['off'];
            $right = $this->parseNot();
            $left = ['kind' => 'logic', 'op' => 'and', 'left' => $left, 'right' => $right, 'off' => $off];
        }
        return $left;
    }

    private function parseNot(): array
    {
        if ($this->isWord('not')) {
            $off = $this->advance()['off'];
            $this->openNest($off); // a not is open until the end of its operand (§5.4)
            $inner = $this->parseNot();
            $this->depth--;
            return ['kind' => 'not', 'inner' => $inner, 'off' => $off];
        }
        return $this->parseComp();
    }

    private function parseComp(): array
    {
        $left = $this->parseOperand();
        $t = $this->peek();
        $op = $t['kind'];
        if (!in_array($op, ['==', '!=', '<', '<=', '>', '>='], true) && !$this->isWord('contains')) {
            if ($left['kind'] === 'empty') {
                $this->syntax($left['off'], 'empty is only allowed with == or !=');
            }
            return $left;
        }
        $opOff = $t['off'];
        // empty is only allowed with == or != (§5.4). Check the left operand
        // before parsing the right, so its earlier position wins (§3).
        if ($left['kind'] === 'empty' && !in_array($op, ['==', '!='], true)) {
            $this->syntax($left['off'], 'empty is only allowed with == or !=');
        }
        $this->advance();
        $right = $this->parseOperand();
        if ($right['kind'] === 'empty' && !in_array($op, ['==', '!='], true)) {
            $this->syntax($right['off'], 'empty is only allowed with == or !=');
        }
        return ['kind' => 'cmp', 'op' => $op === 'word' ? 'contains' : $op,
            'left' => $left, 'right' => $right, 'off' => $opOff];
    }

    private function parseOperand(): array
    {
        if ($this->isWord('empty')) {
            return ['kind' => 'empty', 'off' => $this->advance()['off']];
        }
        return $this->parsePostfix();
    }

    private function parsePostfix(): array
    {
        $headOff = $this->peek()['off'];
        $primary = $this->parsePrimary();
        $primaryOptional = false;
        if ($this->isOp('?')) {
            $this->advance();
            $primaryOptional = true;
        }
        $steps = [];
        while (true) {
            if ($this->isOp('.')) {
                $this->advance();
                $t = $this->peek();
                if ($t['kind'] !== 'word') {
                    $this->syntax($t['off'], 'expected a property name after "."');
                }
                $key = $t['value'];
                $off = $t['off'];
                $this->advance();
                $optional = false;
                if ($this->isOp('?')) {
                    $this->advance();
                    $optional = true;
                }
                $steps[] = ['op' => 'dot', 'key' => $key, 'optional' => $optional, 'off' => $off];
            } elseif ($this->isOp('[')) {
                $off = $this->advance()['off'];
                $this->openNest($off); // a lookup counts too (§5.4)
                $keyExpr = $this->parsePipe();
                $this->expect(']');
                $this->depth--;
                $optional = false;
                if ($this->isOp('?')) {
                    $this->advance();
                    $optional = true;
                }
                $steps[] = ['op' => 'index', 'key' => $keyExpr, 'optional' => $optional, 'off' => $off];
            } else {
                break;
            }
        }
        if ($steps === [] && !$primaryOptional) {
            return $primary;
        }
        return ['kind' => 'postfix', 'primary' => $primary, 'primaryOptional' => $primaryOptional,
            'steps' => $steps, 'head' => $headOff, 'off' => $headOff];
    }

    private function parsePrimary(): array
    {
        $t = $this->peek();
        $off = $t['off'];
        switch ($t['kind']) {
            case 'word':
                $w = $t['value'];
                if ($w === 'nil' || $w === 'true' || $w === 'false') {
                    $this->advance();
                    return ['kind' => 'lit', 'value' => $w === 'nil' ? null : ($w === 'true'), 'off' => $off];
                }
                if (Scanner::reserved($w)) {
                    $this->syntax($off, 'unexpected keyword ' . $w);
                }
                $this->advance();
                if (!$this->declared($w, $off)) {
                    $this->note('undeclared-variable', $off, 'undeclared variable: ' . $w);
                }
                return ['kind' => 'var', 'name' => $w, 'off' => $off];
            case 'number':
                $this->advance();
                return ['kind' => 'lit', 'value' => $t['value'], 'off' => $off];
            case 'string':
                $this->advance();
                return ['kind' => 'lit', 'value' => $t['value'], 'off' => $off];
            case 'app':
                // $app must be followed by '.' and a registered key (§4.7). It is
                // not a value by itself, so $app | json, $app["k"] and $app? are
                // syntax-errors at the token that is not the required '.'.
                $this->advance();
                if (!$this->isOp('.')) {
                    $this->syntax($this->peek()['off'], '$app must be followed by .key');
                }
                $this->advance();
                $kt = $this->peek();
                if ($kt['kind'] !== 'word') {
                    $this->syntax($kt['off'], 'expected a key after $app.');
                }
                $key = $kt['value'];
                $this->advance();
                if (!in_array($key, $this->appKeys, true)) {
                    $this->note('undeclared-variable', $off, 'unregistered $app key: ' . $key);
                }
                return ['kind' => 'app', 'key' => $key, 'off' => $off];
            case '[':
                return $this->parseList();
            case '{':
                return $this->parseMap();
            case '(':
                $this->advance();
                $this->openNest($off);
                $inner = $this->parsePipe();
                if ($this->isOp('..')) {
                    $rangeOff = $this->advance()['off'];
                    $end = $this->parsePipe();
                    $this->expect(')');
                    $this->depth--;
                    return ['kind' => 'range', 'start' => $inner, 'end' => $end, 'off' => $rangeOff, 'head' => $off];
                }
                $this->expect(')');
                $this->depth--;
                return ['kind' => 'group', 'inner' => $inner, 'off' => $off];
            default:
                $this->syntax($off, 'expected an expression');
        }
    }

    private function parseList(): array
    {
        $off = $this->expect('[')['off'];
        $this->openNest($off);
        $items = [];
        if (!$this->isOp(']')) {
            $items[] = $this->parseNoPipe();
            while ($this->isOp(',')) {
                $this->advance();
                if ($this->isOp(']')) {
                    break;
                }
                $items[] = $this->parseNoPipe();
            }
        }
        $this->expect(']');
        $this->depth--;
        return ['kind' => 'list', 'items' => $items, 'off' => $off];
    }

    private function parseMap(): array
    {
        $off = $this->expect('{')['off'];
        $this->openNest($off);
        $entries = [];
        if (!$this->isOp('}')) {
            $entries[] = $this->parseMapEntry();
            while ($this->isOp(',')) {
                $this->advance();
                if ($this->isOp('}')) {
                    break;
                }
                $entries[] = $this->parseMapEntry();
            }
        }
        $this->expect('}');
        $this->depth--;
        return ['kind' => 'map', 'entries' => $entries, 'off' => $off];
    }

    private function parseMapEntry(): array
    {
        $t = $this->peek();
        if ($t['kind'] === 'word') {
            $key = $t['value'];
            $this->advance();
        } elseif ($t['kind'] === 'string') {
            $key = $t['value'];
            $this->advance();
        } else {
            $this->syntax($t['off'], 'expected a map key');
        }
        $this->expect(':');
        $value = $this->parseNoPipe();
        return [$key, $value];
    }
}

/** Internal: unwinds the parser after a recorded syntax error. */
final class ParseAbort extends \Exception
{
}
