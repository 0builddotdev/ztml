<?php

declare(strict_types=1);

/**
 * Regression tests for every example in the slice 1–6 review
 * (ztml-php-review.md). Plain PHP, no dependencies. PHP warnings are turned
 * into exceptions so they cannot stay hidden.
 *
 *   php php/tests/review.php
 */

require dirname(__DIR__) . '/ztml.php';

use Ztml\Ztml;
use Ztml\ZtmlError;

set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$passed = 0;
$failed = 0;
$failures = [];

/**
 * One case: template, data (host value), mode, and the expected output bytes
 * or the expected "code line:column" error.
 */
function checkCase(string $name, string $template, mixed $data, string $mode, ?string $wantOut, ?string $wantErr): void
{
    global $passed, $failed, $failures;
    $gotOut = null;
    $gotErr = null;
    try {
        $gotOut = Ztml::render(Ztml::compile($template), $data, $mode);
    } catch (ZtmlError $e) {
        $gotErr = $e->toCodeLineColumn();
    } catch (Throwable $e) {
        $gotErr = 'CRASH ' . get_class($e) . ': ' . $e->getMessage();
    }
    if ($wantErr !== null) {
        $ok = $gotErr === $wantErr;
        $detail = "want error $wantErr, got " . ($gotErr ?? 'output ' . json_encode($gotOut));
    } else {
        $ok = $gotErr === null && $gotOut === $wantOut;
        $detail = "want output " . json_encode($wantOut) . ", got "
            . ($gotErr !== null ? "error $gotErr" : json_encode($gotOut));
    }
    if ($ok) {
        $passed++;
    } else {
        $failed++;
        $failures[] = "$name: $detail";
    }
}

$empty = new stdClass(); // an empty map (C1)

// ---- F1. `<!--` in an on* attribute (§8.5) --------------------------------

checkCase('F1 <!-- in code', "<!-- @props x --><b onclick=\"<!-- /*\nf(' */ + {{ x | json }})\">x</b>",
    ['x' => "');alert(1)//"], 'strict', null, 'invalid-interpolation 2:10');
checkCase('F1 &lt;!-- in code', "<!-- @props x --><b onclick=\"&lt;!-- /*\nf(' */ + {{ x | json }})\">x</b>",
    ['x' => "');alert(1)//"], 'strict', null, 'invalid-interpolation 2:10');
checkCase('F1 --> in code', '<b onclick="--> {{ 1 | json }}">x</b>',
    $empty, 'strict', null, 'invalid-interpolation 1:17');
checkCase('F1 <!-- inside a string stays allowed', '<b onclick="f(\'<!--\', {{ 1 | json }})">x</b>',
    $empty, 'strict', '<b onclick="f(\'<!--\', 1)">x</b>', null);
checkCase('F1 <!-- inside a comment stays allowed', '<b onclick="/* <!-- */ {{ 1 | json }}">x</b>',
    $empty, 'strict', '<b onclick="/* <!-- */ 1">x</b>', null);

// ---- Report ---------------------------------------------------------------

echo "Review tests: $passed passed, $failed failed\n";
if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);
