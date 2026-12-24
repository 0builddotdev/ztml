<?php

declare(strict_types=1);

namespace Ztml;

/**
 * JSON scripts (§7.2): the compile-time parse of a data-zt-json-merge body and
 * the RFC 7396 merge patch. The body is one JSON object read into §4.1 values;
 * mistakes are syntax-errors at the offending token / opening quote, an early
 * end or empty body at the end tag's `<`, and `{{` / `<!--` are errors even
 * inside a string. Serialization reuses Json::encode (§7.1).
 */
final class JsonScript
{
    private int $pos;
    private array $error = [];

    private function __construct(
        private readonly string $s,
        private readonly int $end,
        private readonly int $endTagOff,
    ) {
        $this->pos = 0;
    }

    /**
     * Parse the body [$start, $end) as one JSON object. Returns the map (or null
     * on error) and the compile errors with their original-template offsets.
     *
     * @return array{value: ?ZtmlMap, errors: list<array>}
     */
    public static function parseBody(string $s, int $start, int $end, int $endTagOff): array
    {
        $errors = [];
        // `{{` and `<!--` are errors even inside a string (§7.2, §6.2, §6.3).
        for ($j = $start; $j < $end; $j++) {
            if ($s[$j] === '{' && $j + 1 < $end && $s[$j + 1] === '{') {
                $errors[] = ['code' => 'invalid-interpolation', 'offset' => $j, 'message' => '{{ }} in a JSON script'];
            } elseif ($s[$j] === '<' && substr($s, $j, 4) === '<!--') {
                $errors[] = ['code' => 'syntax-error', 'offset' => $j, 'message' => '<!-- in a JSON script'];
            }
        }
        $p = new self($s, $end, $endTagOff);
        $p->pos = $start;
        try {
            $p->skipWs();
            if ($p->pos >= $end) {
                $p->fail($endTagOff, 'empty JSON script body');
            }
            if ($s[$p->pos] !== '{') {
                $p->fail($p->pos, 'the body must be one JSON object');
            }
            // The body's opening { counts as the first nesting level (§7.2).
            $value = $p->object(1);
            $p->skipWs();
            if ($p->pos < $end) {
                $p->fail($p->pos, 'unexpected content after the JSON object');
            }
            return ['value' => $value, 'errors' => $errors];
        } catch (BodyAbort $e) {
            $errors[] = $p->error;
            return ['value' => null, 'errors' => $errors];
        }
    }

    /**
     * Apply a JSON Merge Patch (RFC 7396, §7.2). A nil change removes the key; a
     * map change recurses (into an empty map when the target isn't a map); any
     * other change replaces/adds. Keys that stay keep their position, new keys
     * follow in change order. The inputs are never mutated. A nil value means no
     * changes at all.
     */
    public static function mergePatch(mixed $body, mixed $changes): mixed
    {
        if ($changes === null) {
            return $body;
        }
        if (!$changes instanceof ZtmlMap) {
            return $changes;
        }
        $result = new ZtmlMap($body instanceof ZtmlMap ? $body->entries() : []);
        foreach ($changes->entries() as [$key, $value]) {
            if ($value === null) {
                $result->remove($key);
            } elseif ($value instanceof ZtmlMap) {
                $result->set($key, self::mergePatch($result->get($key), $value));
            } else {
                $result->set($key, $value);
            }
        }
        return $result;
    }

    private function fail(int $off, string $msg): never
    {
        $this->error = ['code' => 'syntax-error', 'offset' => $off, 'message' => $msg];
        throw new BodyAbort();
    }

    private function skipWs(): void
    {
        while ($this->pos < $this->end) {
            $c = $this->s[$this->pos];
            if ($c === ' ' || $c === "\t" || $c === "\n" || $c === "\r") {
                $this->pos++;
            } else {
                break;
            }
        }
    }

    private function peek(): string
    {
        return $this->pos < $this->end ? $this->s[$this->pos] : '';
    }

    private function value(int $depth): mixed
    {
        if ($this->pos >= $this->end) {
            $this->fail($this->endTagOff, 'the body ends too early');
        }
        $c = $this->s[$this->pos];
        if ($c === '{' || $c === '[') {
            // §7.2: a { or [ inside 100 others, counting the one of the body, is a
            // syntax-error at that character. $depth is this bracket's number (the
            // body is 1). Checking while parsing keeps deep input off the PHP stack.
            if ($depth > 100) {
                $this->fail($this->pos, 'JSON nested too deep');
            }
            return $c === '{' ? $this->object($depth) : $this->array($depth);
        }
        if ($c === '"') {
            return $this->string();
        }
        return $this->token();
    }

    private function object(int $depth): ZtmlMap
    {
        $this->pos++; // {
        $map = new ZtmlMap();
        $this->skipWs();
        if ($this->peek() === '}') {
            $this->pos++;
            return $map;
        }
        while (true) {
            $this->skipWs();
            if ($this->peek() !== '"') {
                $this->fail($this->pos < $this->end ? $this->pos : $this->endTagOff, 'expected an object key string');
            }
            $key = $this->string();
            $this->skipWs();
            if ($this->peek() !== ':') {
                $this->fail($this->pos < $this->end ? $this->pos : $this->endTagOff, 'expected ":" after object key');
            }
            $this->pos++;
            $this->skipWs();
            $map->set($key, $this->value($depth + 1));
            $this->skipWs();
            $c = $this->peek();
            if ($c === '}') {
                $this->pos++;
                return $map;
            }
            if ($c !== ',') {
                $this->fail($this->pos < $this->end ? $this->pos : $this->endTagOff, 'expected "," or "}" in object');
            }
            $this->pos++;
        }
    }

    private function array(int $depth): ZtmlList
    {
        $this->pos++; // [
        $items = [];
        $this->skipWs();
        if ($this->peek() === ']') {
            $this->pos++;
            return new ZtmlList($items);
        }
        while (true) {
            $this->skipWs();
            $items[] = $this->value($depth + 1);
            $this->skipWs();
            $c = $this->peek();
            if ($c === ']') {
                $this->pos++;
                return new ZtmlList($items);
            }
            if ($c !== ',') {
                $this->fail($this->pos < $this->end ? $this->pos : $this->endTagOff, 'expected "," or "]" in array');
            }
            $this->pos++;
        }
    }



    private function string(): string
    {
        $open = $this->pos;
        $this->pos++; // opening quote
        $out = '';
        while (true) {
            if ($this->pos >= $this->end) {
                $this->fail($open, 'unclosed string');
            }
            $c = $this->s[$this->pos];
            $o = ord($c);
            if ($c === '"') {
                $this->pos++;
                return $out;
            }
            if ($o < 0x20) {
                $this->fail($open, 'line break or control character in string');
            }
            if ($c !== '\\') {
                $len = $o < 0x80 ? 1 : ($o < 0xE0 ? 2 : ($o < 0xF0 ? 3 : 4));
                $len = min($len, $this->end - $this->pos);
                $out .= substr($this->s, $this->pos, $len);
                $this->pos += $len;
                continue;
            }
            $this->pos++;
            if ($this->pos >= $this->end) {
                $this->fail($open, 'unclosed string escape');
            }
            $e = $this->s[$this->pos];
            $this->pos++;
            switch ($e) {
                case '"': $out .= '"'; break;
                case '\\': $out .= '\\'; break;
                case '/': $out .= '/'; break;
                case 'b': $out .= "\x08"; break;
                case 'f': $out .= "\x0C"; break;
                case 'n': $out .= "\n"; break;
                case 'r': $out .= "\r"; break;
                case 't': $out .= "\t"; break;
                case 'u':
                    $cp = $this->hex4($open);
                    if ($cp >= 0xD800 && $cp <= 0xDBFF) {
                        if ($this->pos + 1 < $this->end && $this->s[$this->pos] === '\\'
                            && $this->s[$this->pos + 1] === 'u') {
                            $this->pos += 2;
                            $low = $this->hex4($open);
                            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                                $cp = 0x10000 + (($cp - 0xD800) << 10) + ($low - 0xDC00);
                                $out .= Utf8::encode($cp);
                                break;
                            }
                        }
                        $this->fail($open, 'unpaired surrogate escape');
                    }
                    if ($cp >= 0xDC00 && $cp <= 0xDFFF) {
                        $this->fail($open, 'unpaired surrogate escape');
                    }
                    $out .= Utf8::encode($cp);
                    break;
                default:
                    $this->fail($open, 'invalid string escape');
            }
        }
    }

    private function hex4(int $open): int
    {
        if ($this->pos + 4 > $this->end) {
            $this->fail($open, 'incomplete \\u escape');
        }
        $hex = substr($this->s, $this->pos, 4);
        // \z anchors absolutely (PCRE's $ also matches before a final LF;
        // review M1). Safe today: $hex is always exactly 4 characters.
        if (preg_match('/^[0-9a-fA-F]{4}\z/', $hex) !== 1) {
            $this->fail($open, 'invalid \\u escape');
        }
        $this->pos += 4;
        return (int) hexdec($hex);
    }

    /** A run of [A-Za-z0-9_.+-] outside a string is one token (§7.2). */
    private function token(): mixed
    {
        $start = $this->pos;
        while ($this->pos < $this->end && preg_match('/[A-Za-z0-9_.+\-]/', $this->s[$this->pos]) === 1) {
            $this->pos++;
        }
        if ($this->pos === $start) {
            $this->fail($start, 'unexpected character in JSON body');
        }
        $tok = substr($this->s, $start, $this->pos - $start);
        if ($tok === 'true') {
            return true;
        }
        if ($tok === 'false') {
            return false;
        }
        if ($tok === 'null') {
            return null;
        }
        // \z anchors absolutely (PCRE's $ also matches before a final LF;
        // review M1). Safe today: a token is only [A-Za-z0-9_.+-] characters.
        if (preg_match('/^-?(0|[1-9][0-9]*)(\.[0-9]+)?([eE][+-]?[0-9]+)?\z/', $tok) === 1) {
            $v = (float) $tok;
            if (is_finite($v)) {
                return $v;
            }
        }
        $this->fail($start, 'invalid JSON token: ' . $tok);
    }
}

/** Internal: unwinds the body parser after a recorded syntax error. */
final class BodyAbort extends \Exception
{
}
