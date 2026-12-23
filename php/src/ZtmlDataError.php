<?php

declare(strict_types=1);

namespace Ztml;

/**
 * Invalid host data (§4.1, §4.2): a value that can't become a ztml value, or
 * a JSON string the decoder rejects. This is not a template error, so it is a
 * separate class from ZtmlError and carries no §3 code or template position
 * (review C4, settling GAPS.md G1). For JSON input it may carry a line and
 * column in the JSON text as a convenience.
 */
final class ZtmlDataError extends \RuntimeException
{
    public readonly ?int $jsonLine;
    public readonly ?int $jsonColumn;

    public function __construct(string $message, ?int $jsonLine = null, ?int $jsonColumn = null)
    {
        $this->jsonLine = $jsonLine;
        $this->jsonColumn = $jsonColumn;
        if ($jsonLine !== null && $jsonColumn !== null) {
            $message .= sprintf(' at %d:%d in the JSON text', $jsonLine, $jsonColumn);
        }
        parent::__construct($message);
    }
}
