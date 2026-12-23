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

    public function __construct(public readonly string $text)
    {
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
        $lineStart = $this->lineStarts[$lo];
        $col = 1;
        for ($i = $lineStart; $i < $offset; $i++) {
            if ((ord($this->text[$i]) & 0xC0) !== 0x80) {
                $col++;
            }
        }
        return [$lo + 1, $col];
    }

    public function error(string $code, int $offset, string $message = ''): ZtmlError
    {
        [$line, $col] = $this->position($offset);
        return new ZtmlError($code, $line, $col, $message);
    }
}
