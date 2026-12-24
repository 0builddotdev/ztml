<?php

declare(strict_types=1);

namespace Ztml;

/**
 * The original template bytes and the position mapping of §3: lines and
 * columns start at 1, a line ends at each LF (CR alone does not end a line),
 * and columns count code points. Positions always refer to the template as
 * written, before any comment or directive removal and before character
 * references are decoded (§6.4).
 */
final class Source
{
    /** @var list<int> byte offset of the first character of each line */
    private readonly array $lineStarts;

    public readonly string $text;

    public function __construct(string $text, public readonly string $path = 'template')
    {
        // §6: a byte order mark (U+FEFF, UTF-8 EF BB BF) as the first character of
        // a file isn't part of the template. It isn't output, and columns are
        // counted without it. This applies to every file, also a rendered one, so
        // it is stripped here where each file's Source is built. Anywhere else
        // U+FEFF is an ordinary character and is left alone.
        if (str_starts_with($text, "\xEF\xBB\xBF")) {
            $text = substr($text, 3);
        }
        $this->text = $text;
        $starts = [0];
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            if ($text[$i] === "\n") {
                $starts[] = $i + 1;
            }
        }
        $this->lineStarts = $starts;
    }

    /** @return array{0: int, 1: int} line and column of a byte offset */
    public function position(int $offset): array
    {
        [$lo, $lineStart] = $this->lineIndex($offset);
        $col = 1;
        for ($i = $lineStart; $i < $offset; $i++) {
            if ((ord($this->text[$i]) & 0xC0) !== 0x80) {
                $col++;
            }
        }
        return [$lo + 1, $col];
    }

    /**
     * The byte offset just after the last LF before $offset (0 if none): the
     * start of the line containing $offset. Binary search over the precomputed
     * line starts, so it is O(log n) even when the file has no newlines (§5.2
     * unit rule; review K).
     */
    public function lineStartOf(int $offset): int
    {
        return $this->lineIndex($offset)[1];
    }

    /** @return array{0: int, 1: int} line index and line-start byte offset */
    private function lineIndex(int $offset): array
    {
        $offset = max(0, min($offset, strlen($this->text)));
        $lo = 0;
        $hi = count($this->lineStarts) - 1;
        while ($lo < $hi) {
            $mid = intdiv($lo + $hi + 1, 2);
            if ($this->lineStarts[$mid] <= $offset) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }
        return [$lo, $this->lineStarts[$lo]];
    }

    public function error(string $code, int $offset, string $message = ''): ZtmlError
    {
        [$line, $col] = $this->position($offset);
        return new ZtmlError($code, $line, $col, $message, $this->path);
    }
}
