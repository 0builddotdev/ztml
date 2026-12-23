<?php

declare(strict_types=1);

/**
 * Engine tests beyond the conformance suite (PORTING.md): host binding (§4.2),
 * rendering one compiled template twice with different data, and random input
 * that must never cause a PHP error or warning. Plain PHP, no dependencies.
 *
 *   php php/tests/engine/run.php
 */

require dirname(__DIR__, 2) . '/ztml.php';

use Ztml\Host;
use Ztml\Json;
use Ztml\Ztml;
use Ztml\ZtmlDataError;
use Ztml\ZtmlError;
use Ztml\ZtmlList;
use Ztml\ZtmlMap;

// PHP warnings and notices are engine bugs: turn them into exceptions for
// every check, not only the random-input section (review E7).
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

$passed = 0;
$failed = 0;
$failures = [];

function check(bool $ok, string $name, string $detail = ''): void
{
    global $passed, $failed, $failures;
    if ($ok) {
        $passed++;
    } else {
        $failed++;
        $failures[] = $name . ($detail !== '' ? ": $detail" : '');
    }
}

function renderOk(string $template, mixed $data, string $mode = 'strict'): ?string
{
    try {
        return Ztml::render(Ztml::compile($template), $data, $mode);
    } catch (ZtmlError $e) {
        return null;
    }
}

// ---- Spec version (§2, PORTING.md) ----------------------------------------

$versionFile = dirname(__DIR__, 3) . '/VERSION';
$version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : null;
check($version === Ztml::SPEC_VERSION, 'SPEC_VERSION matches VERSION file', var_export([$version, Ztml::SPEC_VERSION], true));

// ---- Host binding (§4.2) --------------------------------------------------

$list = Host::bind([1, 2, 3]);
check($list instanceof ZtmlList && $list->items === [1.0, 2.0, 3.0], 'host list of ints');

$map = Host::bind(['b' => 1, 'a' => 2]);
check($map instanceof ZtmlMap, 'host assoc array is a map');
check($map instanceof ZtmlMap && array_map(fn($e) => $e[0], $map->entries()) === ['b', 'a'], 'host map keeps order');

check(Host::bind(5) === 5.0, 'host int becomes float');
check(Host::bind(1.5) === 1.5, 'host float kept');
check(Host::bind(true) === true && Host::bind(false) === false, 'host bool kept');
check(Host::bind(null) === null, 'host null kept');
check(Host::bind('héllo') === 'héllo', 'host UTF-8 string kept');

$dt = Host::bind(new DateTimeImmutable('2024-01-02T03:04:05+00:00'));
check(is_string($dt) && str_starts_with($dt, '2024-01-02T03:04:05'), 'host DateTime -> ISO-8601');

$js = Host::bind(new class implements JsonSerializable {
    public function jsonSerialize(): mixed
    {
        return ['x' => 1];
    }
});
check($js instanceof ZtmlMap && $js->get('x') === 1.0, 'host JsonSerializable');

$obj = Host::bind(new class {
    public string $name = 'ada';
    public int $age = 36;
});
check($obj instanceof ZtmlMap && $obj->get('name') === 'ada' && $obj->get('age') === 36.0, 'host object public props');

$nested = Host::bind(['items' => [['n' => 1], ['n' => 2]]]);
check($nested instanceof ZtmlMap && $nested->get('items') instanceof ZtmlList, 'host nested binding');

try {
    Host::bind("\xB1\x31");
    check(false, 'host invalid UTF-8 rejected');
} catch (ZtmlDataError $e) {
    check(true, 'host invalid UTF-8 rejected');
}
try {
    Host::bind(INF);
    check(false, 'host non-finite rejected');
} catch (ZtmlDataError $e) {
    check(true, 'host non-finite rejected');
}

// Render through the public API with a host array.
$out = renderOk('<!-- @props user -->{{ user.name }} is {{ user.age }}', ['user' => ['name' => 'Ada', 'age' => 36]]);
check($out === 'Ada is 36', 'render with host array', var_export($out, true));

// ---- C1. Empty data is an empty map at the top level ----------------------

$noProps = Ztml::compile('hello');
check($noProps->render(new ZtmlMap()) === 'hello', 'render empty map');
check(Ztml::render($noProps) === 'hello', 'C1 render with no data');
check(Ztml::render($noProps, []) === 'hello', 'C1 render with empty array');
check(Ztml::render($noProps, new stdClass()) === 'hello', 'C1 render with empty stdClass');
// A nested [] is still a list, not a map (C5).
$nestedList = Host::bind(['xs' => []]);
check($nestedList instanceof ZtmlMap && $nestedList->get('xs') instanceof ZtmlList, 'C1/C5 nested [] is a list');
check(Host::bind([]) instanceof ZtmlList, 'C1 Host::bind([]) alone is still a list');
// A non-map top level is a data error, not a template error (C4).
try {
    Ztml::render($noProps, [1, 2]);
    check(false, 'C1 non-map top level rejected');
} catch (ZtmlDataError $e) {
    check(true, 'C1 non-map top level rejected');
}

// ---- C2. Map keys and property names are checked for valid UTF-8 ----------

try {
    Host::bind(["\xB1\x31" => 1]);
    check(false, 'C2 invalid UTF-8 array key rejected');
} catch (ZtmlDataError $e) {
    check(true, 'C2 invalid UTF-8 array key rejected');
}
$badKeyObj = new stdClass();
$badKeyObj->{"\xB1\x31"} = 1;
try {
    Host::bind($badKeyObj);
    check(false, 'C2 invalid UTF-8 property name rejected');
} catch (ZtmlDataError $e) {
    check(true, 'C2 invalid UTF-8 property name rejected');
}
// A valid non-ASCII key is kept.
$utf8Key = Host::bind(['clé' => 1]);
check($utf8Key instanceof ZtmlMap && $utf8Key->get('clé') === 1.0, 'C2 valid UTF-8 key kept');

// ---- C3. Self-referential structures are stopped at a depth limit ---------

$cycle = new stdClass();
$cycle->self = $cycle;
try {
    Host::bind($cycle);
    check(false, 'C3 object cycle rejected');
} catch (ZtmlDataError $e) {
    check(true, 'C3 object cycle rejected');
}
$cycleArr = [];
$cycleArr['self'] = &$cycleArr;
try {
    Host::bind($cycleArr);
    check(false, 'C3 array cycle rejected');
} catch (ZtmlDataError $e) {
    check(true, 'C3 array cycle rejected');
}
// Deep-but-finite nesting within the limit still binds.
$deep = 1;
for ($i = 0; $i < 100; $i++) {
    $deep = [$deep];
}
check(Host::bind($deep) instanceof ZtmlList, 'C3 finite deep nesting binds');

// ---- C4. Invalid JSON is a data error, not a template error ---------------

foreach (['"\ud800"', '1e999', 'NaN', '{"a":1,}', "\xB1\x31", '[1,]'] as $badJson) {
    try {
        Json::decode($badJson);
        check(false, 'C4 invalid JSON rejected: ' . $badJson);
    } catch (ZtmlDataError $e) {
        check(true, 'C4 invalid JSON rejected: ' . $badJson);
    } catch (ZtmlError $e) {
        check(false, 'C4 invalid JSON must not be a ZtmlError: ' . $badJson);
    }
}
// A valid decode still works and keeps order.
$okJson = Json::decode('{"b":1,"a":2}');
check($okJson instanceof ZtmlMap && array_map(fn($e) => $e[0], $okJson->entries()) === ['b', 'a'], 'C4 valid JSON keeps order');

// ---- Re-render one compiled template with different data ------------------

$t = Ztml::compile('<!-- @props name, items --><b>{{ name }}</b><i data-zt-for="x in items">{{ x }},</i>');
$dataA = Json::decode('{"name":"A","items":[1,2]}');
$dataB = Json::decode('{"name":"B","items":[9]}');
$renderedA = $t->render($dataA, 'strict');
$renderedB = $t->render($dataB, 'strict');
$renderedA2 = $t->render($dataA, 'strict');
check($renderedA === '<b>A</b><i>1,</i><i>2,</i>', 're-render data A', var_export($renderedA, true));
check($renderedB === '<b>B</b><i>9,</i>', 're-render data B', var_export($renderedB, true));
check($renderedA2 === $renderedA, 're-render data A again is unchanged');

// A loop with forloop must not leak between renders.
$loop = Ztml::compile('<!-- @props xs --><span data-zt-for="x in xs">{{ forloop.index }}:{{ x }}</span>');
$r1 = $loop->render(Json::decode('{"xs":["a","b"]}'), 'strict');
$r2 = $loop->render(Json::decode('{"xs":["c"]}'), 'strict');
check($r1 === '<span>1:a</span><span>2:b</span>', 'loop render 1', var_export($r1, true));
check($r2 === '<span>1:c</span>', 'loop render 2 (no leak)', var_export($r2, true));

// ---- Random input never causes a PHP error or warning ---------------------

$fragments = [
    '<div>', '</div>', '<p>', '</p>', '<template>', '</template>', '<svg>', '</svg>',
    '<br>', '<img src=a>', '<script>', '</script>', '<textarea>', '</textarea>',
    '{{ x }}', '{{ x | json }}', '{{ nope }}', '{{ 1 + }}', '{{ (1..3) }}',
    '<!-- @props x -->', '<!-- @props x, y -->', '<!-- note -->', '<!doctype html>',
    ' data-zt-if="x"', ' data-zt-for="x in xs"', ' data-zt-else', ' data-zt-unless="x"',
    ' data-zt-bind:id="x"', ' data-zt-class="{ a: x }"', ' data-zt-html="x"',
    ' data-zt-iff="x"', ' onclick="f({{ x | json }})"', ' href="{{ x }}"',
    'text', ' ', "\n", "\t", '<', '>', '&', '&lt;', '&#39;', '&quot', '"', "'", '/',
    ' data-zt-elsif="x"', ' class="a"', ' data-zt-for="forloop in xs"',
];
$dataSets = [
    [],
    ['x' => 1, 'xs' => [1, 2, 3]],
    ['x' => 'a&b<c>', 'xs' => ['k' => 'v']],
    ['x' => null, 'xs' => null],
    ['x' => true, 'xs' => []],
    ['x' => ['nested' => ['deep' => 1]], 'xs' => [['a' => 1]]],
];

mt_srand(20261223);
$randomRuns = 3000;
$crashes = 0;
for ($i = 0; $i < $randomRuns; $i++) {
    $template = '';
    $len = mt_rand(0, 14);
    for ($k = 0; $k < $len; $k++) {
        $template .= $fragments[mt_rand(0, count($fragments) - 1)];
    }
    $data = $dataSets[mt_rand(0, count($dataSets) - 1)];
    $mode = mt_rand(0, 1) === 0 ? 'strict' : 'lax';
    try {
        $compiled = Ztml::compile($template);
        Ztml::render($compiled, $data, $mode);
    } catch (ZtmlError $e) {
        // Expected: random templates are often invalid.
    } catch (Throwable $e) {
        $crashes++;
        if ($crashes <= 5) {
            $failures[] = 'random crash: ' . get_class($e) . ': ' . $e->getMessage()
                . ' template=' . var_export($template, true);
        }
    }
}
check($crashes === 0, 'random input never crashes', "$crashes crashes in $randomRuns runs");

// Random raw bytes must also never crash the compiler.
$byteCrashes = 0;
for ($i = 0; $i < 1500; $i++) {
    $bytes = '';
    $len = mt_rand(0, 40);
    for ($k = 0; $k < $len; $k++) {
        $bytes .= chr(mt_rand(0, 255));
    }
    try {
        Ztml::compile($bytes);
    } catch (ZtmlError $e) {
        // expected
    } catch (Throwable $e) {
        $byteCrashes++;
        if ($byteCrashes <= 5) {
            $failures[] = 'byte crash: ' . get_class($e) . ': ' . $e->getMessage();
        }
    }
}
check($byteCrashes === 0, 'random bytes never crash compiler', "$byteCrashes crashes");

// ---- Report ---------------------------------------------------------------

echo "Engine tests: $passed passed, $failed failed\n";
if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);