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

/**
 * One case with files (§5.6): the entry text, a map of path => file text, and
 * the expected output bytes or the "code line:column [path]" error. With
 * $entryPath the entry is compiled as that path (Ztml::compileFile, the loader
 * serves it); without, the entry is a pathless string and no target means the
 * entry. $wantCalls, when given, is the exact list of paths the loader must be
 * asked for (an invalid path never reaches the loader).
 */
function checkFiles(string $name, string $entry, array $files, ?string $wantOut, ?string $wantErr, ?string $entryPath = null, ?array $wantCalls = null): void
{
    global $passed, $failed, $failures;
    $calls = [];
    $all = $files;
    if ($entryPath !== null) {
        $all[$entryPath] = $entry;
    }
    $loader = function (string $p) use ($all, &$calls): ?string {
        $calls[] = $p;
        return $all[$p] ?? null;
    };
    $gotOut = null;
    $gotErr = null;
    try {
        $t = $entryPath === null ? Ztml::compile($entry, [], $loader) : Ztml::compileFile($entryPath, $loader);
        $gotOut = Ztml::render($t, new stdClass());
    } catch (ZtmlError $e) {
        $gotErr = $e->toConformance();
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
    if ($ok && $wantCalls !== null && $calls !== $wantCalls) {
        $ok = false;
        $detail = 'loader calls ' . json_encode($calls) . ', want ' . json_encode($wantCalls);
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

// ---- F2. Place of a {{ checked before its content (§8.5, A2) --------------

checkCase('F2 unclosed after /', '<b onclick="/{{ 1">x</b>',
    $empty, 'strict', null, 'invalid-interpolation 1:14');

// ---- F3. data-zt-html content error in a file that breaks off (§3, A1) ----

checkCase('F3 html content before broken tag', '<b data-zt-html="nil">t<i',
    $empty, 'strict', null, 'syntax-error 1:23');

// ---- E1. Units next to {{ }} (§5.2 Whitespace) -----------------------------

checkCase('E1a newline after element', "<b data-zt-if=\"true\">x</b>\n{{ 1 }}\n",
    $empty, 'strict', "<b>x</b>\n1\n", null);
checkCase('E1b indentation before element', "{{ 1 }}\n  <b data-zt-if=\"true\">x</b>\n",
    $empty, 'strict', "1\n  <b>x</b>\n", null);
checkCase('E1c template around interpolation', "<template data-zt-if=\"true\">\n{{ 1 }}\n</template>\n",
    $empty, 'strict', "1\n", null);

// ---- E2. Chain whose last element ends the file (§5.2) ---------------------

checkCase('E2 else at EOF', "<b data-zt-if=\"true\">x</b>\n<p data-zt-else></p>",
    $empty, 'strict', "<b>x</b>\n", null);

// ---- E3. for … else depends on L, not on output (§5.2 Loops) ---------------

checkCase('E3 empty-body loop', '<template data-zt-for="i in (1..2)"></template><p data-zt-else>none</p>',
    $empty, 'strict', '', null);
checkCase('E3 loop ran but printed nothing', '<!-- @props xs --><template data-zt-for="x in xs">{{ nil }}</template><p data-zt-else>none</p>',
    ['xs' => [1, 2]], 'strict', '', null);
checkCase('E3 for with if prints nothing, no else allowed', '<!-- @props xs --><i data-zt-for="x in xs" data-zt-if="false">{{ x }}</i>',
    ['xs' => [1, 2]], 'strict', '', null);
checkCase('E3 empty sequence renders else', '<!-- @props xs --><template data-zt-for="x in xs">{{ x }}</template><p data-zt-else>none</p>',
    ['xs' => []], 'strict', '<p>none</p>', null);

// ---- E4. Elements inside a directive element need end tags (§5.2) ----------

checkCase('E4a unclosed inner element', '<b data-zt-if="true"><b>x</b>',
    $empty, 'strict', null, 'syntax-error 1:1');
checkCase('E4b self-close outside svg/math', '<b data-zt-if="false"><i/>x</b>',
    $empty, 'strict', null, 'syntax-error 1:28');
checkCase('E4b self-close inside svg is fine', '<svg data-zt-if="true"><i/></svg>',
    $empty, 'strict', '<svg><i/></svg>', null);

// ---- E5. nil as an optional filter argument (§5.5) -------------------------

checkCase('E5 join: nil', '{{ [1] | join: nil }}',
    $empty, 'strict', null, 'type-error 1:10');
checkCase('E5 sort: nil', '{{ [1] | sort: nil }}',
    $empty, 'strict', null, 'type-error 1:10');
checkCase('E5 sum: nil', '{{ [1] | sum: nil }}',
    $empty, 'strict', null, 'type-error 1:10');
checkCase('E5 round: nil', '{{ 1.5 | round: nil }}',
    $empty, 'strict', null, 'type-error 1:10');
checkCase('E5 slice length nil', '{{ [1, 2] | slice: 0, nil }}',
    $empty, 'strict', null, 'type-error 1:13');
checkCase('E5 truncate ellipsis nil', '{{ "abc" | truncate: 2, nil }}',
    $empty, 'strict', null, 'type-error 1:12');
checkCase('E5 truncatewords ellipsis nil', '{{ "a b" | truncatewords: 1, nil }}',
    $empty, 'strict', null, 'type-error 1:12');
checkCase('E5 default: nil stays allowed', '{{ nil | default: nil }}',
    $empty, 'strict', '', null);
checkCase('E5 where value nil stays allowed', '{{ [{ a: 1 }] | where: "a", nil }}',
    $empty, 'strict', null, 'not-printable 1:4');
checkCase('E5 nil input still propagates without checks', '{{ nil | join: nil }}',
    $empty, 'strict', '', null);
checkCase('E5 absent optional arguments still default', '{{ [1, 2] | join }} {{ 1.5 | round }} {{ "abcdef" | truncate: 5 }}',
    $empty, 'strict', '1 2 2 ab...', null);

// ---- E6. {{ directly after < in title/textarea (§6.3) ----------------------

checkCase('E6 title', '<title><{{ 1 }}</title>',
    $empty, 'strict', null, 'invalid-interpolation 1:9');
checkCase('E6 textarea', '<textarea><{{ 1 }}</textarea>',
    $empty, 'strict', null, 'invalid-interpolation 1:12');

// ---- E7. Errors in directives (§5.2, §3) -----------------------------------

checkCase('E7a orphan else with if', '<b data-zt-else data-zt-if="1">x</b>',
    $empty, 'strict', null, 'invalid-directive 1:4');
checkCase('E7b else with value and if', '<b data-zt-else="x" data-zt-if="1">x</b>',
    $empty, 'strict', null, 'invalid-directive 1:4');
checkCase('E7c loop var declared before broken collection', '<b title="{{ i }}" data-zt-for="i in (1..">x</b>',
    $empty, 'strict', null, 'syntax-error 1:42');
checkCase('E7d for without value', '<b data-zt-for>x</b>',
    $empty, 'strict', null, 'syntax-error 1:4');

// ---- B1. URL/style values print left to right (§5.2, §3) -------------------

checkCase('B1 href list before missing', '<!-- @props m, z --><a href="{{ m }}{{ z }}">',
    ['m' => [1]], 'strict', null, 'not-printable 1:33');
checkCase('B1 style list before missing', '<!-- @props m, z --><a style="{{ m }}{{ z }}">',
    ['m' => [1]], 'strict', null, 'not-printable 1:34');
checkCase('B1 href two values join into a scheme', '<!-- @props a, b --><a href="{{ a }}{{ b }}">x</a>',
    ['a' => 'java', 'b' => 'script:alert(1)'], 'strict', '<a href="about:invalid#ztml">x</a>', null);
checkCase('B1 href safe scheme still works', '<!-- @props phone --><a href="sms:{{ phone }}">x</a>',
    ['phone' => '123'], 'strict', '<a href="sms:123">x</a>', null);

// ---- A1. Earliest error wins past an unclosed construct (§3) ---------------

checkCase('A1a unclosed string after name', '{{ a" }}',
    $empty, 'strict', null, 'undeclared-variable 1:4');
checkCase('A1b unclosed string after unknown filter', '{{ 1 | nope" }}',
    $empty, 'strict', null, 'unknown-filter 1:8');
checkCase('A1c unclosed string after )', '{{ )" }}',
    $empty, 'strict', null, 'syntax-error 1:4');
checkCase('A1d empty before )', '{{ empty > ) }}',
    $empty, 'strict', null, 'syntax-error 1:4');
checkCase('A1e unclosed value in unclosed tag', '<b title="{{ 1" x',
    $empty, 'strict', null, 'syntax-error 1:1');

// ---- A2. {{ where it isn't allowed (§6.3, §8.2) -----------------------------

checkCase('A2a end tag', '</p {{ 1 }}>',
    $empty, 'strict', null, 'invalid-interpolation 1:5');
checkCase('A2b animate attribute unclosed', '<set by="{{ 1">',
    $empty, 'strict', null, 'invalid-interpolation 1:10');
checkCase('A2c animate attribute two interps', '<set by="{{ 1 }}{{ 2">',
    $empty, 'strict', null, 'invalid-interpolation 1:10');

// ---- A3. Unsupported reference outside a string (§6.4) ---------------------

checkCase('A3 nbsp joins nothing', '<!-- @props e -->{{ e&nbsp;1 }}',
    $empty, 'strict', null, 'syntax-error 1:22');

// ---- A4. Unknown statement name before place (§5.3) ------------------------

checkCase('A4 unknown statement after output', 'x<!-- @z -->',
    $empty, 'strict', null, 'syntax-error 1:7');

// ---- G1. `\` before {{ must not turn off the on* check (§8.5, review 2) ----

checkCase('G1 backslash-escaped {{ in string', "<!-- @props x --><b onclick=\"f('\\{{ x | json }}')\">x</b>",
    ['x' => "');alert(1)//"], 'strict', null, 'invalid-interpolation 1:34');
checkCase('G1 later {{ also checked', "<!-- @props x --><b onclick=\"f('\\{{ x | json }}'); g({{ x }})\">x</b>",
    ['x' => "');alert(1)//"], 'strict', null, 'invalid-interpolation 1:34');
checkCase('G1 backslash before reference then {{', "<!-- @props x --><b onclick=\"'\\&nbsp;{{ x }}'; {{ x }}\">x</b>",
    ['x' => "');alert(1)//"], 'strict', null, 'invalid-interpolation 1:38');

// ---- G2. Strings compare by code point, not as numbers (§5.4, §5.5) --------

checkCase('G2 "10" < "9"', '{{ "10" < "9" }}',
    $empty, 'strict', 'true', null);
checkCase('G2 "1e1" <= "10"', '{{ "1e1" <= "10" }}',
    $empty, 'strict', 'false', null);
checkCase('G2 sort numeric-looking strings', '{{ ["10", "9", "1e1", "010"] | sort | join }}',
    $empty, 'strict', '010 10 1e1 9', null);
checkCase('G2 sort by key numeric-looking strings', '{{ [{ k: "10" }, { k: "9" }] | sort: "k" | map: "k" | join }}',
    $empty, 'strict', '10 9', null);

// ---- H1. Markup ends text even inside {{ }} in title/textarea (§6.1, §6.2) --

checkCase('H1 markup inside {{ unclosed', '<title>{{ 1 <b }}</title>',
    $empty, 'strict', null, 'syntax-error 1:8');
checkCase('H1 markup inside string unclosed', "<title>{{ '<b>' }}</title>",
    $empty, 'strict', null, 'syntax-error 1:11');
checkCase('H1 earlier interp error wins over markup', '<title>{{ y }}<i></title>',
    $empty, 'strict', null, 'undeclared-variable 1:11');
checkCase('H1 textarea markup inside {{', '<textarea>{{ 1 <b }}</textarea>',
    $empty, 'strict', null, 'syntax-error 1:11');
checkCase('H1 comparison < still works in title', '<title>{{ 1 < 2 }}</title>',
    $empty, 'strict', '<title>true</title>', null);

// ---- H2. Errors before the place where a file breaks off (§3, §5.2) --------

checkCase('H2 unclosed element before broken {{', '<b data-zt-if="true">{{',
    $empty, 'strict', null, 'syntax-error 1:1');
checkCase('H2 unclosed element before raw {{', '<b data-zt-if="true"><script>{{</script>',
    $empty, 'strict', null, 'syntax-error 1:1');
checkCase('H2 first else placement wins', '<b data-zt-else data-zt-else></',
    $empty, 'strict', null, 'invalid-directive 1:4');
checkCase('H2 first else placement wins (closed)', '<b data-zt-else data-zt-else></b>',
    $empty, 'strict', null, 'invalid-directive 1:4');
checkCase('H2 duplicate if before broken value', '<b data-zt-if="1" data-zt-if=b{{',
    $empty, 'strict', null, 'invalid-directive 1:19');
checkCase('H2 else-with-value = before broken {{', '<b data-zt-if="true">x</b><p data-zt-else={{',
    $empty, 'strict', null, 'syntax-error 1:42');
checkCase('H2 unreadable inner tag still wins', '<b data-zt-if="true">t<i',
    $empty, 'strict', null, 'syntax-error 1:23');

// ---- H3. The | json rule needs a complete expression (§8.5) ----------------

checkCase('H3 unclosed on* interp is syntax-error', '<b onclick="{{ 1">x</b>',
    $empty, 'strict', null, 'syntax-error 1:13');
checkCase('H3 place still checked for unclosed', '<b onclick="/{{ 1">x</b>',
    $empty, 'strict', null, 'invalid-interpolation 1:14');
checkCase('H3 closed without json still invalid', '<b onclick="{{ 1 }}">x</b>',
    $empty, 'strict', null, 'invalid-interpolation 1:13');
checkCase('H3 closed with json is fine', '<b onclick="{{ 1 | json }}">x</b>',
    $empty, 'strict', '<b onclick="1">x</b>', null);

// ---- H4. Wrong arity is checked only once all arguments parse (§5.4) --------

checkCase('H4 decode error in argument beats wrong-arity', "{{ 1 | minus: 1, '&p;' }}",
    $empty, 'strict', null, 'syntax-error 1:18');
checkCase('H4 decode error in argument beats unknown-filter', "{{ 1 | nope: 1, '&p;' }}",
    $empty, 'strict', null, 'syntax-error 1:17');
checkCase('H4 earlier filter arity still wins over later decode', "{{ 1 | minus: 1, 2 | upcase: '&p;' }}",
    $empty, 'strict', null, 'wrong-arity 1:8');
checkCase('H4 normal wrong-arity still reported', '{{ 1 | minus: 1, 2 }}',
    $empty, 'strict', null, 'wrong-arity 1:8');
checkCase('H4 normal unknown-filter still reported', '{{ 1 | nope }}',
    $empty, 'strict', null, 'unknown-filter 1:8');

// ---- H5. Clarified in 0.3.0-draft (§5.2, §5.3, §5.4) -------------------------

checkCase('H5 form feed before @ is an ordinary comment', "<!--\f@props x -->",
    $empty, 'strict', "<!--\f@props x -->", null);
checkCase('H5 @props1 is an unknown statement', '<!-- @props1 -->',
    $empty, 'strict', null, 'syntax-error 1:6');
checkCase('H5 @props_x is an unknown statement', '<!-- @props_x -->',
    $empty, 'strict', null, 'syntax-error 1:6');
checkCase('H5 chain place before missing value', '<b data-zt-elsif></b>',
    $empty, 'strict', null, 'invalid-directive 1:4');
checkCase('H5 non-orphan elsif without value still syntax-error', '<b data-zt-if="true">x</b><b data-zt-elsif></b>',
    $empty, 'strict', null, 'syntax-error 1:30');
checkCase('H5 special-content error does not hide unclosed element', '<b data-zt-if="true"><script><!--</script>',
    $empty, 'strict', null, 'syntax-error 1:1');

// ---- J1. An element that has its end tag is not "unclosed" (§5.2, §3) -------
// After a broken {{ in text or an error inside a special element, keep reading
// tokens to the end of the file; the earliest error wins (review 3).

checkCase('J1 unclosed {{ then end tag', '<b data-zt-if="true">{{</b>',
    $empty, 'strict', null, 'syntax-error 1:22');
checkCase('J1 unclosed string then end tag', "<b data-zt-if=\"true\">{{ 'a</b>",
    $empty, 'strict', null, 'syntax-error 1:25');
checkCase('J1 {{ in script then end tags', '<b data-zt-if="true"><script>{{</script></b>',
    $empty, 'strict', null, 'invalid-interpolation 1:30');
checkCase('J1 <!-- in script then end tags', '<b data-zt-if="true"><script><!--</script></b>',
    $empty, 'strict', null, 'syntax-error 1:30');
checkCase('J1 markup in title then end tags', '<b data-zt-if="true"><title><i</title></b>',
    $empty, 'strict', null, 'syntax-error 1:29');
checkCase('J1 earlier undeclared wins over title markup', '<title data-zt-if="true">{{ y }}<i></title>',
    $empty, 'strict', null, 'undeclared-variable 1:29');
checkCase('J1 without the end tag the element is unclosed', '<b data-zt-if="true">{{',
    $empty, 'strict', null, 'syntax-error 1:1');

// ---- J2. elsif with nothing before it, plus else on the same tag (§5.2, §3) --

checkCase('J2 orphan elsif before else reports at elsif', '<b data-zt-elsif="true" data-zt-else>x</b>',
    $empty, 'strict', null, 'invalid-directive 1:4');
checkCase('J2 else before elsif reports at else', '<b data-zt-else data-zt-elsif="true">x</b>',
    $empty, 'strict', null, 'invalid-directive 1:4');

// ---- J3. Unsupported reference in a string that is also unclosed (§5.4) -----

checkCase('J3 decode error in first string beats wrong-arity', '{{ 1 | replace: "&nbsp;, "size" }}',
    $empty, 'strict', null, 'syntax-error 1:17');

// ---- L1. {{ in an unquoted directive value (§5.2, §6.3) --------------------
// An unquoted value *without* {{ is a syntax-error at its first character; with
// {{ the {{ is an invalid-interpolation at its own position, not a syntax-error
// at the value start (review 4).

checkCase('L1 unquoted value then {{', '<b data-zt-if=x{{ 1 }}>x</b>',
    $empty, 'strict', null, 'invalid-interpolation 1:16');
checkCase('L1 unquoted value with quote then {{', "<b data-zt-if=b'{{ 1 }}'>x</b>",
    $empty, 'strict', null, 'invalid-interpolation 1:17');
checkCase('L1 unquoted without {{ stays syntax-error', "<!-- @props ok -->\n<p data-zt-if=ok>a</p>",
    $empty, 'strict', null, 'syntax-error 2:15');
checkCase('L1 empty unquoted value with {{', "<!-- @props ok -->\n<p data-zt-if={{ ok }}>a</p>",
    $empty, 'strict', null, 'invalid-interpolation 2:15');
checkCase('L1 else = with {{ stays syntax-error at =', '<b data-zt-if="true">x</b><p data-zt-else={{ 1 }}>y</p>',
    $empty, 'strict', null, 'syntax-error 1:42');

// ---- L2. elsif with else after a loop (§5.2, §3) ---------------------------
// The first elsif/else attribute gives the element its branch identity, so an
// elsif+else element after a loop is an elsif for placement: "elsif can't follow
// a loop" is reported at the elsif, earlier than the combination at the else.

checkCase('L2 elsif+else after a loop reports at elsif', '<br data-zt-for="i in [1]"><b data-zt-elsif="true" data-zt-else>x</b>',
    $empty, 'strict', null, 'invalid-directive 1:31');
checkCase('L2 elsif+else after a plain if reports at else', '<b data-zt-if="false">a</b><b data-zt-elsif="true" data-zt-else>x</b>',
    $empty, 'strict', null, 'invalid-directive 1:52');

// ---- M1. A line break at the end of a path is rejected (§5.6, review 5) ----
// PCRE's $ also matches before a final LF, so the path/block-name patterns
// must anchor with \z. The error is a syntax-error at the opening quote,
// before the loader is called (wantCalls = []).

checkFiles('M1 path ends with line break', '<b data-zt-render="\'p\n\'"></b>',
    ['p' => 'x'], null, 'syntax-error 1:20', null, []);
checkFiles('M1 path name ends with line break', '<b data-zt-render="\'p\n/q\'"></b>',
    ['p/q' => 'x'], null, 'syntax-error 1:20', null, []);
checkFiles('M1 path with line break before block', '<b data-zt-render="\'p\n#b\'"></b>',
    ['p' => '<i data-zt-fragment="b">x</i>'], null, 'syntax-error 1:20', null, []);
checkFiles('M1 block name ends with line break', '<b data-zt-render="\'p#b\n\'"></b>',
    ['p' => '<i data-zt-fragment="b">x</i>'], null, 'syntax-error 1:20', null, []);
checkFiles('M1 layout path ends with line break', '<!-- @layout \'p\n\' -->',
    ['p' => '<b data-zt-slot></b>'], null, 'syntax-error 1:14', null, []);
// Valid paths still load (the fix must not over-reject).
checkFiles('M1 valid path still loads', '<b data-zt-render="\'p\'"></b>',
    ['p' => 'x'], '<b>x</b>', null, null, ['p']);
checkFiles('M1 valid path#block still loads', '<b data-zt-render="\'p#b\'"></b>',
    ['p' => '<i data-zt-fragment="b">x</i>'], '<b><i>x</i></b>', null, null, ['p']);

// ---- M2. The order of files with @layout (§5.6, review 5) ------------------
// Files are ordered by where they are named, left to right. An @layout stands
// before all output, so its file is checked before the renders' files.

checkFiles('M2 layout file before render files', '<!-- @layout \'a\' --><p data-zt-render="\'b\'"></p>',
    ['a' => '{{ x }}<b data-zt-slot></b>', 'b' => "\n{{ y }}\n"], null, 'undeclared-variable 1:4 a');
// Left to right among renders, and outer before inner when nested.
checkFiles('M2 renders left to right', '<i data-zt-render="\'a\'"></i><i data-zt-render="\'b\'"></i>',
    ['a' => '{{ x }}', 'b' => '{{ y }}'], null, 'undeclared-variable 1:4 a');
checkFiles('M2 nested render: outer named first', '<i data-zt-render="\'b\'"><i data-zt-render="\'a\'"></i></i>',
    ['a' => '{{ x }}', 'b' => '{{ y }}'], null, 'undeclared-variable 1:4 b');
// A misplaced @layout is still the file's own error (invalid-layout at the @).
checkFiles('M2 layout after output is invalid-layout', '<p data-zt-render="\'b\'"></p><!-- @layout \'a\' -->',
    ['a' => '{{ x }}', 'b' => '{{ y }}'], null, 'invalid-layout 1:34');

// ---- M3. The entry path (review 5, public API) ------------------------------
// A site can have its own file named "template". With compileFile the entry
// has the host's path; a pathless string entry cannot be named by any target,
// so "template" goes to the loader like any other path.

checkFiles('M3 page renders a site file named template', '<i data-zt-render="\'template\'"></i>',
    ['template' => 'I am the site file'], '<i>I am the site file</i>', null, 'pages/home', ['pages/home', 'template']);
checkFiles('M3 pathless entry: template goes to the loader', '<i data-zt-render="\'template\'"></i>',
    ['template' => 'I am the site file'], '<i>I am the site file</i>', null, null, ['template']);
checkFiles('M3 pathless entry is not a file', '<i data-zt-render="\'template\'"></i>',
    [], null, 'unknown-block 1:20', null, ['template']);
checkFiles('M3 entry path renders itself', '<!-- @props n: 1 -->{{ n }}<template data-zt-if="n < 3"><template data-zt-render="\'template\', n: (n | plus: 1)"></template></template>',
    [], '123', null, 'template', ['template']);
checkFiles('M3 unconditional self-render hits the depth limit', '<p data-zt-render="\'template\'"></p>',
    [], null, 'limit-exceeded 1:20', 'template', ['template']);
checkFiles('M3 error in the page carries the page path', '{{ x }}',
    [], null, 'undeclared-variable 1:4 pages/home', 'pages/home', ['pages/home']);

// ---- §6.2 markup browsers read differently (0.3.0-draft, security) ---------

// The two examples from §6.2: markup that looks like text here runs in a browser.
checkCase('6.2 noscript style end', '<noscript><style>a::after { content: "</noscript><script>" }</style></noscript>',
    [], 'strict', null, 'syntax-error 1:39');
checkCase('6.2 svg style markup', '<svg><style>a::after { content: "<img src=x onerror=run()>" }</style></svg>',
    [], 'strict', null, 'syntax-error 1:34');
// Special content of both kinds counts inside <noscript>. The noscript is closed
// so the §6.2 content error stands. Left unclosed, U1's unclosed-noscript error at
// its '<' (1:1) is earlier and wins (§3): the </noscript> is title text, not an end
// tag, so the noscript never gets its end tag.
checkCase('6.2 noscript title content', '<noscript><title></noscript></title></noscript>',
    [], 'strict', null, 'syntax-error 1:18');
checkCase('6.2 noscript title content, unclosed noscript', '<noscript><title></noscript></title>',
    [], 'strict', null, 'syntax-error 1:1');
// noscript's own start-tag attribute is not inside an open noscript yet.
checkCase('6.2 noscript own attribute is safe', '<noscript title="</noscript>">x</noscript>',
    [], 'strict', '<noscript title="</noscript>">x</noscript>', null);
// Case-insensitive; a directive value is exempt (not output).
checkCase('6.2 noscript case-insensitive', '<noscript><p title="</NOSCRIPT>">x</p></noscript>',
    [], 'strict', null, 'syntax-error 1:21');
checkCase('6.2 noscript directive value exempt', '<noscript><p data-zt-if="\'</noscript>\' != nil">x</p></noscript>',
    [], 'strict', '<noscript><p>x</p></noscript>', null);
// </noscript must be followed by whitespace, / or >; a letter is a different name.
checkCase('6.2 noscript plural is safe', '<noscript><style>"</noscripts>"</style></noscript>',
    [], 'strict', '<noscript><style>"</noscripts>"</style></noscript>', null);
// Once noscript is closed the rule no longer applies.
checkCase('6.2 after noscript closes', '<noscript>x</noscript><style>"</noscript>"</style>',
    [], 'strict', '<noscript>x</noscript><style>"</noscript>"</style>', null);
// U2: a foreignObject does NOT reset the raw-text rule — markup in a style inside
// an open svg is an error even in a foreignObject (§6.2). (It still resets the
// self-close context, §5.2; see the U2 self-close case below.) A nested svg also
// re-applies the rule.
checkCase('U2 raw-text markup in svg foreignObject', '<svg><foreignObject><style>"<b>"</style></foreignObject></svg>',
    [], 'strict', null, 'syntax-error 1:29');
checkCase('6.2 svg inside foreignObject', '<svg><foreignObject><svg><style>"<b>"</style></svg></foreignObject></svg>',
    [], 'strict', null, 'syntax-error 1:34');
// In svg/math raw content, < followed by space or a quote is not markup.
checkCase('6.2 svg less-than space/quote safe', '<svg><style>a < b { c: "< 1" }</style></svg>',
    [], 'strict', '<svg><style>a < b { c: "< 1" }</style></svg>', null);


// ---- T1/T2: the security fixes of 56a9fc4 (§6.2, §5.2) --------------------
// Edge cases the conformance suite does not cover.

// T1: a '<' already read in an unquoted noscript value is an earlier
// syntax-error than the {{ that breaks the value (§3).
checkCase('T1 noscript unquoted < before {{', '<noscript><p title=<{{ x }}>x</p></noscript>',
    [], 'strict', null, 'syntax-error 1:20');
// T1: the &lt; workaround is a literal reference, not a '<' byte, so it is safe.
checkCase('T1 noscript static &lt; safe', '<noscript><p title="&lt;">x</p></noscript>',
    [], 'strict', '<noscript><p title="&lt;">x</p></noscript>', null);
// T1: a '<' only inside {{ }} is not checked; the printed value is escaped.
checkCase('T1 noscript < only inside interpolation', '<noscript><p title="{{ \'</noscript>\' }}">x</p></noscript>',
    [], 'strict', '<noscript><p title="&lt;/noscript&gt;">x</p></noscript>', null);
// T2: a foreignObject with no svg/math around it is an ordinary HTML element.
checkCase('T2 top-level foreignObject is HTML', '<foreignObject><style>"<b>"</style></foreignObject>',
    [], 'strict', '<foreignObject><style>"<b>"</style></foreignObject>', null);
// T2: a foreignObject in math is transparent, so a push there is in MathML.
checkCase('T2 push in math foreignObject', '<math><foreignObject><template data-zt-push="s">x</template></foreignObject></math>',
    [], 'strict', null, 'invalid-directive 1:32');
// U2: a foreignObject in svg (even inside math) does NOT reset the raw-text rule:
// the style is still inside an open svg, so its markup is an error (§6.2).
checkCase('U2 math>svg>foreignObject raw-text markup', '<math><svg><foreignObject><style>"<b>"</style></foreignObject></svg></math>',
    [], 'strict', null, 'syntax-error 1:35');
// U2: moved markup (push/stack/render/slot) is an error anywhere inside svg/math,
// also in a foreignObject that is in svg (§6.2).
checkCase('U2 stack in svg foreignObject', '<svg><foreignObject><template data-zt-stack="s"></template></foreignObject></svg><template data-zt-push="s">x</template>',
    [], 'strict', null, 'invalid-directive 1:31');
// The foreignObject still resets the SELF-CLOSE context (§5.2): a directive <p/>
// in a svg foreignObject is in HTML, so '/' does not self-close and is an error.
checkCase('U2 foreignObject resets self-close for directives', '<svg><foreignObject><p data-zt-if="true"/></foreignObject></svg>',
    [], 'strict', null, 'syntax-error 1:41');


// ---- U1: matching end tags for noscript/svg/math (§5.2, §6.2) --------------
// Edge cases the conformance suite does not cover.

// PHP-2: a <div/> inside <noscript> does not self-close, so the </div> closes it
// (not the noscript around it) and the §6.2 '<' in the next attribute is checked.
checkCase('U1 noscript div self-close keeps noscript open', '<div><noscript><div/></div><p title="</noscript>">x</p></noscript></div>',
    [], 'strict', null, 'syntax-error 1:38');
// PHP-2: same in a svg foreignObject; the </div> closes the inner div, the
// foreignObject closes, and the style after it is still in the open svg.
checkCase('U1 svg foreignObject div self-close keeps svg open', '<div><svg><foreignObject><div/></div></foreignObject><style>a<b</style></svg></div>',
    [], 'strict', null, 'syntax-error 1:62');
// A non-directive <div/> inside <noscript> still needs a matching end tag: the
// </noscript> does not match the innermost open element (the div).
checkCase('U1 noscript non-directive needs end tag', '<noscript><div/></noscript>',
    [], 'strict', null, 'syntax-error 1:17');
// The '/' self-close error is for directive elements and noscript itself, not for
// an ordinary element inside noscript that has its matching end tag.
checkCase('U1 noscript ordinary div with end tag is fine', '<noscript><div/></div></noscript>',
    [], 'strict', '<noscript><div/></div></noscript>', null);
// Inside a noscript in a directive element, the parent's </div> does not match the
// innermost open element (the noscript): a mismatch at that end tag's '<'.
checkCase('U1 end tag mismatch inside noscript in directive', '<div data-zt-if="true"><noscript>x</div>',
    [], 'strict', null, 'syntax-error 1:35');
// svg self-closes, so it needs no end tag; an ordinary element after it is fine.
checkCase('U1 svg self-close needs no end tag', '<p><svg/><b>x</b></p>',
    [], 'strict', '<p><svg/><b>x</b></p>', null);


// ---- U2: raw text and moved markup (§6.2, §5.7) ----------------------------
// Edge cases the conformance suite does not cover.

// Raw-text markup is an error in math too, not only svg.
checkCase('U2 math raw-text markup', '<math><style>"<b>"</style></math>',
    [], 'strict', null, 'syntax-error 1:15');
// Moved markup is an error ON a noscript/svg/math element, for all four directives.
checkCase('U2 render on noscript', '<b data-zt-snippet="s">x</b><noscript data-zt-render="s"></noscript>',
    [], 'strict', null, 'invalid-directive 1:39');
checkCase('U2 render on math', '<b data-zt-snippet="s">x</b><math data-zt-render="s"></math>',
    [], 'strict', null, 'invalid-directive 1:35');
checkCase('U2 slot on svg', '<svg data-zt-slot="a"></svg>',
    [], 'strict', null, 'invalid-directive 1:6');
// A top-level foreignObject is still ordinary HTML: raw text there is special.
checkCase('U2 top-level foreignObject raw text is HTML', '<foreignObject><style>"<b>"</style></foreignObject>',
    [], 'strict', '<foreignObject><style>"<b>"</style></foreignObject>', null);


// ---- U3: nesting limits (§5.4, §7.2) ---------------------------------------
// The json-merge limit counts { as well as [ (the suite only nests arrays).
$nestObj100 = str_repeat('{"a":', 100) . '1' . str_repeat('}', 100);
checkCase('U3 json-merge 100 nested objects', '<script type="application/json" data-zt-json-merge="nil">' . $nestObj100 . '</script>',
    [], 'strict', '<script type="application/json">' . $nestObj100 . '</script>', null);
$nestObj101 = str_repeat('{"a":', 101) . '1' . str_repeat('}', 101);
checkCase('U3 json-merge 101 nested objects', '<script type="application/json" data-zt-json-merge="nil">' . $nestObj101 . '</script>',
    [], 'strict', null, 'syntax-error 1:558');


// ---- U4: byte order mark (§6) ----------------------------------------------
// Only the first character of a file is stripped; elsewhere U+FEFF is ordinary.
checkCase('U4 BOM in the middle is ordinary', "x\u{FEFF}y",
    [], 'strict', "x\u{FEFF}y", null);
checkCase('U4 only the first BOM is stripped', "\u{FEFF}\u{FEFF}x",
    [], 'strict', "\u{FEFF}x", null);
checkCase('U4 BOM-only file is empty', "\u{FEFF}",
    [], 'strict', '', null);
// A BOM before @props does not count as output, and columns skip it (§5.3, §6).
checkCase('U4 BOM before props and column', "\u{FEFF}<!-- @props x -->{{ y }}",
    ['x' => 'a'], 'strict', null, 'undeclared-variable 1:21');


// ---- Report ---------------------------------------------------------------

echo "Review tests: $passed passed, $failed failed\n";
if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);
