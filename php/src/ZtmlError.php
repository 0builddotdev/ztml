<?php

declare(strict_types=1);

namespace Ztml;

/**
 * A ztml compile or render error (§3). Carries the spec error code and the
 * position in the original template: line and column start at 1, columns
 * count code points, and a line ends at each LF.
 *
 * The position properties are named errorLine/errorColumn because Exception
 * already declares $line (the PHP source line of the throw).
 */
final class ZtmlError extends \RuntimeException
{
    public readonly string $errorCode;
    public readonly int $errorLine;
    public readonly int $errorColumn;
    /** The path of the file the error is in (§3, §5.6); "template" for the entry. */
    public readonly string $errorPath;

    public function __construct(string $errorCode, int $line, int $column, string $message = '', string $path = 'template', ?\Throwable $previous = null)
    {
        $this->errorCode = $errorCode;
        $this->errorLine = $line;
        $this->errorColumn = $column;
        $this->errorPath = $path;
        $detail = $message !== '' ? $message : $errorCode;
        $file = $path !== 'template' ? " in $path" : '';
        parent::__construct(sprintf('%s%s at %d:%d: %s', $errorCode, $file, $line, $column, $detail), 0, $previous);
    }

    /** The conformance form: "code line:column". */
    public function toCodeLineColumn(): string
    {
        return sprintf('%s %d:%d', $this->errorCode, $this->errorLine, $this->errorColumn);
    }

    /** The conformance form with the file path when it is not the entry (§3). */
    public function toConformance(): string
    {
        $s = $this->toCodeLineColumn();
        if ($this->errorPath !== 'template') {
            $s .= ' ' . $this->errorPath;
        }
        return $s;
    }
}
