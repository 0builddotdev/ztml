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

    public function __construct(string $errorCode, int $line, int $column, string $message = '')
    {
        $this->errorCode = $errorCode;
        $this->errorLine = $line;
        $this->errorColumn = $column;
        $detail = $message !== '' ? $message : $errorCode;
        parent::__construct(sprintf('%s at %d:%d: %s', $errorCode, $line, $column, $detail));
    }

    /** The conformance form: "code line:column". */
    public function toCodeLineColumn(): string
    {
        return sprintf('%s %d:%d', $this->errorCode, $this->errorLine, $this->errorColumn);
    }
}
