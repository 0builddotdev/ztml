<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The ztml JSON decoder (§4.1), the decoder users of this engine get.
 * PHP's json_decode is not used: it loses the map/list distinction for empty
 * containers, decodes integers to int, and replaces unpaired surrogates.
 *
 * - Maps keep insertion order; a repeated key keeps its first position and
 *   takes the last value.
 * - Every number becomes a float; NaN, infinities and overflow are rejected.
 * - Invalid UTF-8 and unpaired surrogate escapes are rejected.
 *
 * Invalid data throws ZtmlDataError (not a template error), optionally with a
 * line:column in the JSON text (review C4, settling php/GAPS.md G1).
 */
final class Json
{
    private const MAX_DEPTH = 1024;

    private int $pos = 0;
    private readonly int $len;

    private function __construct(private readonly string $s)
    {
        $this->len = strlen($s);
    }

    public static function decode(string $json): mixed
    {
        if (!Utf8::isValid($json)) {
            throw new ZtmlDataError('data is not valid UTF-8', 1, 1);
        }
        $d = new self($json);
        $d->skipWs();
        $value = $d->value(0);
        $d->skipWs();
        if ($d->pos !== $d->len) {
            $d->fail('unexpected content after JSON value');
        }
        return $value;
    }

    private function value(int $depth): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            $this->fail('JSON nested too deep');
        }
        if ($this->pos >= $this->len) {
            $this->fail('unexpected end of JSON');
        }
        $c = $this->s[$this->pos];
        return match ($c) {
            '{' => $this->object($depth),
            '[' => $this->array($depth),
            '"' => $this->string(),
            't' => $this->literal('true', true),
            'f' => $this->literal('false', false),
            'n' => $this->literal('null', null),
            default => $this->number(),
        };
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
                $this->fail('expected object key string');
            }
            $key = $this->string();
            $this->skipWs();
            if ($this->peek() !== ':') {
                $this->fail('expected ":" after object key');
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
                $this->fail('expected "," or "}" in object');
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
                $this->fail('expected "," or "]" in array');
            }
            $this->pos++;
        }
    }

    private function string(): string
    {
        $this->pos++; // opening quote
        $out = '';
        while (true) {
            if ($this->pos >= $this->len) {
                $this->fail('unclosed string');
            }
            $c = $this->s[$this->pos];
            $o = ord($c);
            if ($c === '"') {
                $this->pos++;
                return $out;
            }
            if ($o < 0x20) {
                $this->fail('control character in string');
            }
            if ($c !== '\\') {
                // Copy a whole UTF-8 sequence (input is validated UTF-8).
                $len = $o < 0x80 ? 1 : ($o < 0xE0 ? 2 : ($o < 0xF0 ? 3 : 4));
                $out .= substr($this->s, $this->pos, $len);
                $this->pos += $len;
                continue;
            }
            $this->pos++;
            if ($this->pos >= $this->len) {
                $this->fail('unclosed escape');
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
                    $cp = $this->hex4();
                    if ($cp >= 0xD800 && $cp <= 0xDBFF) {
                        // A high surrogate must be followed by a low one.
                        if ($this->pos + 1 < $this->len
                            && $this->s[$this->pos] === '\\'
                            && $this->s[$this->pos + 1] === 'u') {
                            $this->pos += 2;
                            $low = $this->hex4();
                            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                                $cp = 0x10000 + (($cp - 0xD800) << 10) + ($low - 0xDC00);
                                $out .= Utf8::encode($cp);
                                break;
                            }
                        }
                        $this->fail('unpaired surrogate escape');
                    }
                    if ($cp >= 0xDC00 && $cp <= 0xDFFF) {
                        $this->fail('unpaired surrogate escape');
                    }
                    $out .= Utf8::encode($cp);
                    break;
                default:
                    $this->fail('invalid escape \\' . $e);
            }
        }
    }

    private function hex4(): int
    {
        if ($this->pos + 4 > $this->len) {
            $this->fail('incomplete \\u escape');
        }
        $hex = substr($this->s, $this->pos, 4);
        // \z anchors absolutely (PCRE's $ also matches before a final LF;
        // review M1). Safe today: $hex is always exactly 4 characters.
        if (preg_match('/^[0-9a-fA-F]{4}\z/', $hex) !== 1) {
            $this->fail('invalid \\u escape');
        }
        $this->pos += 4;
        return (int) hexdec($hex);
    }

    private function number(): float
    {
        $start = $this->pos;
        if ($this->peek() === '-') {
            $this->pos++;
        }
        $c = $this->peek();
        if ($c === '0') {
            $this->pos++;
        } elseif ($c >= '1' && $c <= '9') {
            $this->digitRun();
        } else {
            $this->fail('invalid number');
        }
        if ($this->peek() === '.') {
            $this->pos++;
            if (!$this->digitRun()) {
                $this->fail('invalid number fraction');
            }
        }
        $c = $this->peek();
        if ($c === 'e' || $c === 'E') {
            $this->pos++;
            $c = $this->peek();
            if ($c === '+' || $c === '-') {
                $this->pos++;
            }
            if (!$this->digitRun()) {
                $this->fail('invalid number exponent');
            }
        }
        $text = substr($this->s, $start, $this->pos - $start);
        $value = (float) $text;
        if (!is_finite($value)) {
            $this->fail('number is not a finite double');
        }
        return $value;
    }

    private function digitRun(): bool
    {
        $start = $this->pos;
        while ($this->pos < $this->len && $this->s[$this->pos] >= '0' && $this->s[$this->pos] <= '9') {
            $this->pos++;
        }
        return $this->pos > $start;
    }

    private function literal(string $word, mixed $value): mixed
    {
        if (substr($this->s, $this->pos, strlen($word)) !== $word) {
            $this->fail('invalid JSON literal');
        }
        $this->pos += strlen($word);
        return $value;
    }

    private function skipWs(): void
    {
        while ($this->pos < $this->len) {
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
        return $this->pos < $this->len ? $this->s[$this->pos] : '';
    }

    private function fail(string $message): never
    {
        $before = substr($this->s, 0, $this->pos);
        $line = substr_count($before, "\n") + 1;
        $lastNl = strrpos($before, "\n");
        $lineText = $lastNl === false ? $before : substr($before, $lastNl + 1);
        throw new ZtmlDataError('invalid JSON: ' . $message, $line, Utf8::count($lineText) + 1);
    }

    /**
     * Serialize a ztml value to compact JSON (§7.1). Numbers use ECMAScript
     * Number::toString; maps keep insertion order. The exact escape set makes
     * every result a valid JavaScript literal (no </script> or <!--).
     */
    public static function encode(mixed $value): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_float($value)) {
            return Number::toString($value);
        }
        if (is_string($value)) {
            return self::encodeString($value);
        }
        if ($value instanceof ZtmlList) {
            $parts = [];
            foreach ($value->items as $item) {
                $parts[] = self::encode($item);
            }
            return '[' . implode(',', $parts) . ']';
        }
        if ($value instanceof ZtmlMap) {
            $parts = [];
            foreach ($value->entries() as [$key, $item]) {
                $parts[] = self::encodeString($key) . ':' . self::encode($item);
            }
            return '{' . implode(',', $parts) . '}';
        }
        throw new \LogicException('not a ztml value');
    }

    private static function encodeString(string $s): string
    {
        $out = '"';
        foreach (Utf8::chars($s) as $ch) {
            $cp = Utf8::ord($ch);
            switch ($cp) {
                case 0x22: $out .= '\\"'; break;
                case 0x5C: $out .= '\\\\'; break;
                case 0x08: $out .= '\\b'; break;
                case 0x09: $out .= '\\t'; break;
                case 0x0A: $out .= '\\n'; break;
                case 0x0C: $out .= '\\f'; break;
                case 0x0D: $out .= '\\r'; break;
                case 0x26: $out .= '\\u0026'; break;
                case 0x3C: $out .= '\\u003c'; break;
                case 0x3E: $out .= '\\u003e'; break;
                case 0x2028: $out .= '\\u2028'; break;
                case 0x2029: $out .= '\\u2029'; break;
                default:
                    if ($cp < 0x20) {
                        $out .= sprintf('\\u%04x', $cp);
                    } else {
                        $out .= $ch;
                    }
            }
        }
        return $out . '"';
    }
}
