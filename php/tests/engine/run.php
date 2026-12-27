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

use Ztml\Cache;
use Ztml\Host;
use Ztml\Json;
use Ztml\Plugin;
use Ztml\Views;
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

function renderError(string $template, mixed $data, string $mode = 'strict'): ?string
{
    try {
        Ztml::render(Ztml::compile($template), $data, $mode);
        return null;
    } catch (ZtmlError $e) {
        return $e->toCodeLineColumn();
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

// ---- §4.2 (0.3.0-draft): host binding rules the suite doesn't cover --------

/** Expect a ZtmlDataError whose message names the location ($needle). */
function dataErr(string $name, callable $f, string $needle = ''): void
{
    try {
        $f();
        check(false, $name, 'expected ZtmlDataError, got none');
    } catch (ZtmlDataError $e) {
        check($needle === '' || str_contains($e->getMessage(), $needle), $name, 'message: ' . $e->getMessage());
    }
}

// Integers outside ±(2^53 - 1) are an error, not rounded (§4.2).
check(Host::bind(9007199254740991) === 9007199254740991.0, '4.2 max safe int binds exactly');
check(Host::bind(-9007199254740991) === -9007199254740991.0, '4.2 min safe int binds exactly');
dataErr('4.2 int above 2^53-1 rejected', fn() => Host::bind(9007199254740992), 'outside');
dataErr('4.2 int below -(2^53-1) rejected', fn() => Host::bind(-9007199254740992), 'outside');
dataErr('4.2 PHP_INT_MAX rejected', fn() => Host::bind(PHP_INT_MAX), 'outside');
// The error says where it is in the data.
dataErr('4.2 int error location', fn() => Host::bind(['posts' => [['author' => 1], ['author' => 9007199254740992]]]), 'posts[1].author');
dataErr('4.2 non-identifier key location', fn() => Host::bind(['first name' => fn() => 1]), '["first name"]');

// A date with a time: whole seconds, the value's time zone, +00:00 for UTC.
check(Host::bind(new DateTimeImmutable('2026-12-23T18:30:00+00:00')) === '2026-12-23T18:30:00+00:00', '4.2 date UTC is +00:00');
check(Host::bind(new DateTimeImmutable('2026-12-23T18:30:00+08:00')) === '2026-12-23T18:30:00+08:00', '4.2 date keeps its time zone');
check(Host::bind(new DateTimeImmutable('2026-12-23T18:30:00.123456+00:00')) === '2026-12-23T18:30:00+00:00', '4.2 date drops the fraction');
check(Host::bind(new DateTimeImmutable('2026-12-23T18:30:00Z')) === '2026-12-23T18:30:00+00:00', '4.2 date Z is +00:00');
check(Host::bind((new DateTimeImmutable('2026-01-01T00:00:00Z'))->setDate(0, 1, 1)) === '0000-01-01T00:00:00+00:00', '4.2 date year 0000 ok');
dataErr('4.2 date year 10000 rejected', fn() => Host::bind((new DateTimeImmutable('2026-01-01T00:00:00Z'))->setDate(10000, 1, 1)), '0000..9999');
dataErr('4.2 date year -1 rejected', fn() => Host::bind((new DateTimeImmutable('2026-01-01T00:00:00Z'))->setDate(-1, 1, 1)), '0000..9999');

// Enums: backed → its value; any other enum is an error.
enum HostSuit: string { case Hearts = 'H'; }
enum HostCode: int { case A = 7; }
enum HostPure { case X; }
enum HostBig: int { case TooBig = 9007199254740992; }
check(Host::bind(HostSuit::Hearts) === 'H', '4.2 backed string enum is its value');
check(Host::bind(HostCode::A) === 7.0, '4.2 backed int enum is its value (float)');
dataErr('4.2 pure enum rejected', fn() => Host::bind(HostPure::X), 'no backing value');
dataErr('4.2 enum value still obeys the int rule', fn() => Host::bind(HostBig::TooBig), 'outside');

// Traversable (other than the mapped kinds), closures and resources are errors.
dataErr('4.2 generator rejected', fn() => Host::bind((function () { yield 1; })()), 'Traversable');
dataErr('4.2 ArrayIterator rejected', fn() => Host::bind(new ArrayIterator([1])), 'Traversable');
dataErr('4.2 closure rejected', fn() => Host::bind(fn() => 1), 'Closure');
dataErr('4.2 closure location', fn() => Host::bind(['posts' => [['author' => fn() => 1]]]), 'posts[0].author');
$hostRes = fopen('php://memory', 'r');
dataErr('4.2 resource rejected', fn() => Host::bind($hostRes), 'resource');
fclose($hostRes);
dataErr('4.2 closed resource rejected', fn() => Host::bind($hostRes), 'resource');
// Objects: map of public properties; none → error unless stdClass.
class HostHidden { private int $x = 1; protected int $y = 2; }
class HostUninit { public string $name; public int $age = 3; }
dataErr('4.2 all-hidden object rejected', fn() => Host::bind(new HostHidden()), 'no public properties');
check(Host::bind(new stdClass()) instanceof ZtmlMap, '4.2 empty stdClass is an empty map');
dataErr('4.2 uninitialized typed property rejected', fn() => Host::bind(new HostUninit()), 'not initialized');
$hostPub = new class { public string $name = 'ada'; };
check(Host::bind($hostPub)->get('name') === 'ada', '4.2 object public properties bind');

// Data can't contain itself; the same value in several places is allowed.
$hostObjCycle = new stdClass(); $hostObjCycle->self = $hostObjCycle;
dataErr('4.2 object cycle rejected', fn() => Host::bind($hostObjCycle), 'contains itself');
$hostArrCycle = []; $hostArrCycle['self'] = &$hostArrCycle;
dataErr('4.2 array cycle rejected', fn() => Host::bind($hostArrCycle), 'contains itself');
// Two references back to itself: a depth limit alone would explore 2^1024 paths.
$hostTwo = []; $hostTwo['x'] = &$hostTwo; $hostTwo['y'] = &$hostTwo;
dataErr('4.2 two self-references rejected fast', fn() => Host::bind($hostTwo), 'contains itself');
$hostMutualA = []; $hostMutualB = []; $hostMutualA['b'] = &$hostMutualB; $hostMutualB['a'] = &$hostMutualA;
dataErr('4.2 mutual array cycle rejected', fn() => Host::bind($hostMutualA), 'contains itself');
// The same object in two places binds once (same instance), no cycle.
$hostShared = new stdClass(); $hostShared->v = 1;
$hostSharedBound = Host::bind(['a' => $hostShared, 'b' => $hostShared]);
check($hostSharedBound->get('a') === $hostSharedBound->get('b'), '4.2 shared object binds once');
// The same array (by reference) in two sibling places is not a cycle.
$hostSharedArr = ['v' => 1];
check(Host::bind(['a' => &$hostSharedArr, 'b' => &$hostSharedArr]) instanceof ZtmlMap, '4.2 shared array siblings ok');
check(count($hostSharedArr) === 1, '4.2 binding leaves host data unchanged (no marker leak)');
// A shared acyclic object graph binds (linear, not exponential).
$hostLeaf = new stdClass(); $hostLeaf->n = 1;
$hostL1 = ['a' => $hostLeaf, 'b' => $hostLeaf];
$hostL2 = ['a' => $hostL1, 'b' => $hostL1];
check(Host::bind($hostL2) instanceof ZtmlMap, '4.2 shared acyclic graph binds');

// The values jsonSerialize() returns are themselves bound and checked.
$hostJsBad = new class implements JsonSerializable { public function jsonSerialize(): mixed { return fn() => 1; } };
dataErr('4.2 jsonSerialize closure rejected', fn() => Host::bind(['posts' => [$hostJsBad]]), 'posts[0]');
$hostJsSelf = new class implements JsonSerializable { public function jsonSerialize(): mixed { return $this; } };
dataErr('4.2 jsonSerialize self is a cycle', fn() => Host::bind($hostJsSelf), 'contains itself');
$hostJsBig = new class implements JsonSerializable { public function jsonSerialize(): mixed { return 9007199254740992; } };
dataErr('4.2 jsonSerialize big int rejected', fn() => Host::bind($hostJsBig), 'outside');
$hostJsUtf8 = new class implements JsonSerializable { public function jsonSerialize(): mixed { return "\xB1\x31"; } };
dataErr('4.2 jsonSerialize invalid UTF-8 rejected', fn() => Host::bind($hostJsUtf8), 'UTF-8');
$hostJsOk = new class implements JsonSerializable { public function jsonSerialize(): mixed { return ['x' => 1]; } };
check(Host::bind($hostJsOk)->get('x') === 1.0, '4.2 jsonSerialize result binds');

// ---- R1. A freed object's spl_object_id must not be reused (§4.2) ----------
// PHP reuses spl_object_id as soon as an object is freed. The temporary object a
// jsonSerialize() returns is freed right after it is bound, so the next one can
// get its id — and, before the fix, its memoized value (three users all came out
// as the first). Every remembered object is now held for the whole conversion
// (HostState::$objects), so an id names one object until bind() finishes.

class R1User implements JsonSerializable {
    public function __construct(private string $n) {}
    public function jsonSerialize(): mixed { $o = new stdClass; $o->name = $this->n; return $o; }
}
$r1Names = static fn(array $users): array => array_map(
    static fn($m) => $m->get('name'),
    Host::bind($users)->items
);
$r1Flat = $r1Names([new R1User('Ada'), new R1User('Bob'), new R1User('Eve')]);
check($r1Flat === ['Ada', 'Bob', 'Eve'], 'R1 fresh jsonSerialize objects keep their own data', json_encode($r1Flat));
// Many fresh objects force id reuse; each must still bind to its own value.
$r1Many = [];
$r1Want = [];
for ($i = 0; $i < 60; $i++) { $r1Many[] = new R1User('u' . $i); $r1Want[] = 'u' . $i; }
check($r1Names($r1Many) === $r1Want, 'R1 many fresh objects do not share a memo');

// Nested jsonSerialize(): the inner JsonSerializable and the stdClass it returns
// are both temporaries freed after binding, at two levels.
class R1Leaf implements JsonSerializable {
    public function __construct(private string $n) {}
    public function jsonSerialize(): mixed { $o = new stdClass; $o->name = $this->n; return $o; }
}
class R1Wrap implements JsonSerializable {
    public function __construct(private string $n) {}
    public function jsonSerialize(): mixed { return new R1Leaf($this->n); }
}
$r1Nested = $r1Names([new R1Wrap('Ada'), new R1Wrap('Bob'), new R1Wrap('Eve')]);
check($r1Nested === ['Ada', 'Bob', 'Eve'], 'R1 nested jsonSerialize keeps its own data', json_encode($r1Nested));
// One jsonSerialize returning several fresh leaves: more temporaries, more reuse.
class R1Pair implements JsonSerializable {
    public function __construct(private string $a, private string $b) {}
    public function jsonSerialize(): mixed { return [new R1Leaf($this->a), new R1Leaf($this->b)]; }
}
$r1PairNames = [];
foreach (Host::bind([new R1Pair('a1', 'b1'), new R1Pair('a2', 'b2')])->items as $pair) {
    foreach ($pair->items as $leaf) { $r1PairNames[] = $leaf->get('name'); }
}
check($r1PairNames === ['a1', 'b1', 'a2', 'b2'], 'R1 several fresh leaves per jsonSerialize', json_encode($r1PairNames));

// Cycle detection still works through a temporary: the object is held while on
// the path, so a reference back to it is a cycle, not a reused id.
class R1Cycle implements JsonSerializable {
    public function jsonSerialize(): mixed { $o = new stdClass; $o->self = $this; return $o; }
}
dataErr('R1 cycle through a jsonSerialize temporary still caught', fn() => Host::bind(new R1Cycle()), 'contains itself');
// A shared object still binds once (memoization intact, now with a live id).
$r1Shared = new R1User('Shared');
$r1SharedBound = Host::bind(['a' => $r1Shared, 'b' => $r1Shared]);
check($r1SharedBound->get('a') === $r1SharedBound->get('b'), 'R1 shared object still binds once');

// The documented depth limit still guards very deep finite data (§4.1).
$hostDeep = 1;
for ($i = 0; $i < 1100; $i++) {
    $hostDeep = [$hostDeep];
}
dataErr('4.2 depth limit still rejects', fn() => Host::bind($hostDeep), 'nested deeper');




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

// ---- Files (§5.6): a loader supplies other templates ----------------------

$files = [
    'ui/card' => "<!-- @props title --><h2>{{ title }}</h2>",
    'list' => "<!-- @props n --><ul><li data-zt-fragment=\"row, n\">{{ n }}</li></ul>",
    'a' => "<!-- @props n -->a{{ n }}<template data-zt-if=\"n > 1\"><template data-zt-render=\"'b', n: (n | minus: 1)\"></template></template>",
    'b' => "<!-- @props n -->b{{ n }}<template data-zt-if=\"n > 1\"><template data-zt-render=\"'a', n: (n | minus: 1)\"></template></template>",
];
$loaderCalls = [];
$fileLoader = function (string $p) use ($files, &$loaderCalls): ?string {
    $loaderCalls[] = $p;
    return $files[$p] ?? null;
};

$ft = Ztml::compile("<i data-zt-render=\"'ui/card', title: 'X'\"></i>", [], $fileLoader);
check($ft->render(new ZtmlMap()) === '<i><h2>X</h2></i>', 'file render', '');

$bt = Ztml::compile("<i data-zt-render=\"'list#row', n: 5\"></i>", [], $fileLoader);
check($bt->render(new ZtmlMap()) === '<i><li>5</li></i>', 'block-in-file render', '');

$mt = Ztml::compile("<i data-zt-render=\"'a', n: 3\"></i>", [], $fileLoader);
check($mt->render(new ZtmlMap()) === '<i>a3b2a1</i>', 'files render each other', '');

// A missing file is unknown-block; an invalid path is a syntax-error and the
// loader is never asked for it (the path is validated before any disk access).
$before = count($loaderCalls);
try {
    Ztml::compile("<i data-zt-render=\"'../secret'\"></i>", [], $fileLoader);
    check(false, 'invalid path rejected before loading');
} catch (ZtmlError $e) {
    check($e->errorCode === 'syntax-error' && count($loaderCalls) === $before, 'invalid path rejected before loading');
}
try {
    Ztml::compile("<i data-zt-render=\"'no/such'\"></i>", [], $fileLoader);
    check(false, 'missing file is unknown-block');
} catch (ZtmlError $e) {
    check($e->errorCode === 'unknown-block', 'missing file is unknown-block');
}
// An error in a rendered file carries that file's path.
try {
    Ztml::compile("<i data-zt-render=\"'bad'\"></i>", [], fn($p) => $p === 'bad' ? '{{ undeclared }}' : null);
    check(false, 'error in file carries path');
} catch (ZtmlError $e) {
    check($e->errorPath === 'bad' && $e->errorCode === 'undeclared-variable', 'error in file carries path');
}

// ---- M3. The entry path (compileFile) and the loader contract (review 5) ---

// compileFile takes the entry from the loader and gives it that path: a site
// file named "template" is just a file, and the page renders it (not itself).
$siteFiles = ['template' => 'I am the site file', 'pages/home' => '<i data-zt-render="\'template\'"></i>'];
$siteCalls = [];
$siteLoader = function (string $p) use ($siteFiles, &$siteCalls): ?string {
    $siteCalls[] = $p;
    return $siteFiles[$p] ?? null;
};
$page = Ztml::compileFile('pages/home', $siteLoader);
check($page->render(new ZtmlMap()) === '<i>I am the site file</i>', 'M3 page renders site file named template');
check($siteCalls === ['pages/home', 'template'], 'M3 entry comes from the loader');

// One compiled page rendered twice with different data (no data stays in it).
$pageT = Ztml::compileFile('pages/home', fn(string $p): ?string => [
    'pages/home' => '<!-- @props who --><i data-zt-render="\'template\', who: who"></i>',
    'template' => '<!-- @props who -->hello {{ who }}',
][$p] ?? null);
$pa = $pageT->render(Json::decode('{"who":"A"}'));
$pb = $pageT->render(Json::decode('{"who":"B"}'));
check($pa === '<i>hello A</i>' && $pb === '<i>hello B</i>', 'M3 compileFile re-render with different data');

// A target naming the entry path renders the entry; the loader is asked once.
$selfCalls = [];
$selfT = Ztml::compileFile('template', function (string $p) use (&$selfCalls): ?string {
    $selfCalls[] = $p;
    return $p === 'template'
        ? '<!-- @props n: 1 -->{{ n }}<template data-zt-if="n < 3"><template data-zt-render="\'template\', n: (n | plus: 1)"></template></template>'
        : null;
});
check($selfT->render(new ZtmlMap()) === '123' && $selfCalls === ['template'], 'M3 entry path renders itself');

// Errors in the entry carry the entry's path, not "template".
try {
    Ztml::compileFile('pages/home', fn($p) => $p === 'pages/home' ? '{{ x }}' : null);
    check(false, 'M3 entry error carries the entry path');
} catch (ZtmlError $e) {
    check($e->errorPath === 'pages/home' && $e->errorCode === 'undeclared-variable', 'M3 entry error carries the entry path');
}

// A pathless string entry cannot be named: "template" goes to the loader.
try {
    Ztml::compile('<i data-zt-render="\'template\'"></i>', [], fn($p) => null);
    check(false, 'M3 pathless entry is not a file');
} catch (ZtmlError $e) {
    check($e->errorCode === 'unknown-block', 'M3 pathless entry is not a file');
}

// The loader contract: string or null. false (as file_get_contents returns)
// is a clear TypeError naming the path, for the entry and for other files.
try {
    Ztml::compileFile('pages/home', fn($p) => false);
    check(false, 'M3 loader false rejected (entry)');
} catch (\TypeError $e) {
    check(str_contains($e->getMessage(), 'pages/home'), 'M3 loader false rejected (entry)');
}
try {
    Ztml::compile('<i data-zt-render="\'other\'"></i>', [], fn($p) => false);
    check(false, 'M3 loader false rejected (file)');
} catch (\TypeError $e) {
    check(str_contains($e->getMessage(), 'other'), 'M3 loader false rejected (file)');
}

// A missing entry file is a clear RuntimeException, not a template error.
try {
    Ztml::compileFile('no/such', fn($p) => null);
    check(false, 'M3 missing entry rejected');
} catch (\RuntimeException $e) {
    check(!($e instanceof ZtmlError) && str_contains($e->getMessage(), 'no/such'), 'M3 missing entry rejected');
}

// The entry path must be a valid §5.6 file path (no #block).
foreach (['', '../x', 'p#b', "p\n", '/abs', 'a//b', '.hidden'] as $badPath) {
    try {
        Ztml::compileFile($badPath, fn($p) => 'x');
        check(false, 'M3 invalid entry path rejected: ' . var_export($badPath, true));
    } catch (\InvalidArgumentException $e) {
        check(true, 'M3 invalid entry path rejected: ' . var_export($badPath, true));
    }
}

// ---- $app (§4.7): registered keys, per-render values, no leak -------------

$appT = Ztml::compile('{{ $app.user.name }}', ['user']);
$appA = Ztml::render($appT, [], 'strict', ['user' => ['name' => 'Ada']]);
$appB = Ztml::render($appT, [], 'strict', ['user' => ['name' => 'Bo']]);
$appA2 = Ztml::render($appT, [], 'strict', ['user' => ['name' => 'Ada']]);
check($appA === 'Ada' && $appB === 'Bo' && $appA2 === 'Ada', '$app per-render values, no leak');
// A registered key without a value is nil, never missing.
$appNil = Ztml::compile('[{{ $app.user }}]', ['user']);
check(Ztml::render($appNil, [], 'strict', []) === '[]', '$app registered key without value is nil');
// An unregistered key is a compile error in both modes.
try {
    Ztml::compile('{{ $app.other }}', ['user']);
    check(false, '$app unregistered key rejected');
} catch (ZtmlError $e) {
    check($e->errorCode === 'undeclared-variable', '$app unregistered key rejected');
}

// ---- Blocks (§5.6): fragment in place, local render, host block -----------

$fragT = Ztml::compile('<b data-zt-fragment="x, a: 1">{{ a }}</b><i data-zt-render="x, a: 2"></i>');
check($fragT->render(new ZtmlMap()) === '<b>1</b><i><b>2</b></i>', 'fragment in place + local render');
$snipT = Ztml::compile('<p data-zt-render="s"></p><b data-zt-snippet="s">hi</b>');
check($snipT->render(new ZtmlMap()) === '<p><b>hi</b></p>', 'snippet rendered by name');
// Host block render: data supplies the inputs; the condition is ignored.
$hostT = Ztml::compile('<p data-zt-if="false" data-zt-fragment="x, a: 1">[{{ a }}]</p>');
check($hostT->render(Json::decode('{"a":9}'), 'strict', null, 'x') === '<p>[9]</p>', 'host block render');

// ---- Slots (§5.6): named fill, unnamed content, fallback ------------------

$slotFiles = ['box' => '<u data-zt-slot="a, v: 1"></u><i data-zt-slot>none</i>'];
$slotLoader = fn($p) => $slotFiles[$p] ?? null;
$slotT = Ztml::compile('<b data-zt-render="\'box\'"><template data-zt-fill="a, v">{{ v }}</template>tail</b>', [], $slotLoader);
check($slotT->render(new ZtmlMap()) === '<b><u>1</u><i>tail</i></b>', 'named fill + unnamed content');
$fallT = Ztml::compile('<b data-zt-render="\'box\'"></b>', [], $slotLoader);
check($fallT->render(new ZtmlMap()) === '<b><u></u><i>none</i></b>', 'slot fallback when not filled');

// ---- JSON scripts (§7.2): encode and merge --------------------------------

$jsonT = Ztml::compile('<!-- @props x --><script type="application/json" data-zt-json="x"></script>');
check($jsonT->render(Json::decode('{"x":{"a":"<b>&"}}')) === '<script type="application/json">{"a":"\\u003cb\\u003e\\u0026"}</script>', 'data-zt-json escapes');
// A merge in a loop starts from the same body each iteration (no mutation).
$mergeT = Ztml::compile('<!-- @props xs --><script data-zt-for="x in xs" type="application/json" data-zt-json-merge="x">{"a":{"k":0}}</script>');
$mergeOut = $mergeT->render(Json::decode('{"xs":[{"a":{"b":1}},{"a":{"c":2,"k":null}}]}'));
check($mergeOut === '<script type="application/json">{"a":{"k":0,"b":1}}</script><script type="application/json">{"a":{"c":2}}</script>', 'merge loop starts fresh');

// ---- data-zt-once (§5.7): per-render freshness, marking ---------------------

// "Once" is once per host render: a second render of the same compiled template
// starts with no keys used (nothing stays in the template).
$onceT = Ztml::compile('<!-- @props x --><b data-zt-once="a">{{ x }}</b><b data-zt-once="a">skip</b>');
$o1 = $onceT->render(Json::decode('{"x":1}'));
$o2 = $onceT->render(Json::decode('{"x":2}'));
$o1b = $onceT->render(Json::decode('{"x":1}'));
check($o1 === '<b>1</b>' && $o2 === '<b>2</b>' && $o1b === '<b>1</b>', 'once resets each render', var_export([$o1, $o2, $o1b], true));
// The first render marks the key even when the element outputs nothing.
$onceEmpty = Ztml::compile('<b data-zt-once="a"></b><b data-zt-once="a">x</b>');
check($onceEmpty->render(new ZtmlMap()) === '<b></b>', 'once marks on empty output');
// A skipped once element evaluates nothing on it or in it (no missing-value).
$onceSkip = Ztml::compile('<!-- @props m --><b data-zt-once="a">1</b><b data-zt-once="a" title="{{ m.x }}">{{ m.y }}</b>');
check($onceSkip->render(Json::decode('{"m":{}}')) === '<b>1</b>', 'once skipped evaluates nothing');
// The key is shared by all files in one render; a second render starts fresh.
$onceFiles = ['part' => '<b data-zt-once="a">p</b>'];
$onceFileT = Ztml::compile('<b data-zt-once="a">e</b><template data-zt-render="\'part\'"></template>', [], fn($p) => $onceFiles[$p] ?? null);
$of1 = $onceFileT->render(new ZtmlMap());
$of2 = $onceFileT->render(new ZtmlMap());
check($of1 === '<b>e</b>' && $of2 === '<b>e</b>', 'once across files, fresh per render', var_export([$of1, $of2], true));


// ---- data-zt-push / data-zt-stack (§5.7): host API and left-over stacks -----

// A stack outputs pushes from the whole render, also after it.
$psT = Ztml::compile('[<template data-zt-stack="s"></template>]<template data-zt-push="s">1</template>-<template data-zt-push="s">2</template>');
check(Ztml::render($psT) === '[12]-', 'stack collects pushes before and after');
// renderResult exposes left-over stacks; render() refuses to drop them silently.
$loT = Ztml::compile('a<template data-zt-push="s">1</template>b<template data-zt-push="t">2</template><template data-zt-push="s">3</template>');
$loRes = Ztml::renderResult($loT);
check($loRes->output === 'ab', 'push outputs nothing at its place');
check($loRes->stacks->entries() === [['s', '13'], ['t', '2']], 'left-over stacks by name and order', json_encode($loRes->stacks->entries()));
try {
    Ztml::render($loT);
    check(false, 'render() throws on left-over stacks');
} catch (\LogicException $e) {
    check(true, 'render() throws on left-over stacks');
}
// Left-over order is by first non-empty content; empty-only stacks are left out.
$ordT = Ztml::compile('<template data-zt-push="a">{{ nil }}</template><template data-zt-push="b">1</template><template data-zt-push="a">2</template><template data-zt-push="c"></template>');
$ordRes = Ztml::renderResult($ordT);
check($ordRes->stacks->entries() === [['b', '1'], ['a', '2']], 'left-over order by first non-empty', json_encode($ordRes->stacks->entries()));
// A stack reached inside a running push is a render error (invalid-directive).
$spT = Ztml::compile('<template data-zt-push="a"><template data-zt-stack="b"></template></template>');
try {
    Ztml::renderResult($spT);
    check(false, 'stack inside push is a render error');
} catch (ZtmlError $e) {
    check($e->errorCode === 'invalid-directive', 'stack inside push is a render error');
}
// Stacks are fresh per render: a second render starts with nothing pushed.
$frT = Ztml::compile('<template data-zt-stack="s"></template>|<template data-zt-push="s">x</template>');
check(Ztml::render($frT) === 'x|' && Ztml::render($frT) === 'x|', 'stacks fresh per render');

// ---- R2. A data-zt-stack body is checked even without its end tag (§5.7) ----
// The whitespace-only body rule is reported as for data-zt-html: the first
// non-whitespace character is a syntax-error there, also if the end tag is
// missing. A whitespace-only (or empty) body with no end tag is instead the
// unclosed directive element at its '<' (§5.2), not a body error.
$compileErr = static function (string $template): ?string {
    try {
        Ztml::compile($template);
        return null;
    } catch (ZtmlError $e) {
        return $e->toCodeLineColumn();
    }
};
$r2WrongEnd = $compileErr('<template data-zt-stack="s"><b data-zt-else></b></p>');
check($r2WrongEnd === 'syntax-error 1:29', 'R2 stack body before a wrong end tag', var_export($r2WrongEnd, true));
$r2Broken = $compileErr('<template data-zt-stack="s">x<b');
check($r2Broken === 'syntax-error 1:29', 'R2 stack body before a broken tag', var_export($r2Broken, true));
$r2NoEnd = $compileErr('<template data-zt-stack="s">x');
// A clean EOF (no break-off/mismatch) also leaves the element unclosed, and that
// §5.2 error at its '<' is earlier than the body character (§3) — exactly as for
// data-zt-html (`<p data-zt-html="x">y` is also syntax-error 1:1). The body check
// still runs; its error wins when a break-off/mismatch suppresses the EOF check.
check($r2NoEnd === 'syntax-error 1:1', 'R2 stack body, clean EOF: unclosed element wins as for html', var_export($r2NoEnd, true));
$r2Empty = $compileErr('<template data-zt-stack="s">');
check($r2Empty === 'syntax-error 1:1', 'R2 empty stack with no end tag is the unclosed element', var_export($r2Empty, true));
$r2Ws = $compileErr('<template data-zt-stack="s">   ');
check($r2Ws === 'syntax-error 1:1', 'R2 whitespace-only stack with no end tag is the unclosed element', var_export($r2Ws, true));
$r2WithEnd = $compileErr('<template data-zt-stack="s"> x</template>');
check($r2WithEnd === 'syntax-error 1:30', 'R2 stack body with its end tag still checked', var_export($r2WithEnd, true));

// ---- R3. Many pushes to one stack are linear (§5.7) -------------------------
// addPush appends in place with .=; 20,000 pushes to one stack must take less
// than a second. Copying the whole stack for each push was quadratic (~4s here).
$r3N = 20000;
$r3Chunk = str_repeat('x', 200);
$r3T = Ztml::compile('<!-- @props xs --><template data-zt-stack="s"></template>'
    . '<template data-zt-for="i in xs"><template data-zt-push="s">' . $r3Chunk . '</template></template>');
$r3Start = hrtime(true);
$r3Res = Ztml::renderResult($r3T, ['xs' => range(1, $r3N)]);
$r3Time = (hrtime(true) - $r3Start) / 1e9;
check($r3Res->output === str_repeat($r3Chunk, $r3N), 'R3 20,000 pushes collect in order', 'len=' . strlen($r3Res->output));
check($r3Time < 1.0, 'R3 20,000 pushes take less than a second', sprintf('%.3fs', $r3Time));


// ---- Re-render one compiled template (blocks + files + $app) twice --------

$comboFiles = ['row' => '<!-- @props n --><li>{{ n }}:{{ $app.tag }}</li>'];
$comboLoader = fn($p) => $comboFiles[$p] ?? null;
$combo = Ztml::compile('<ul data-zt-for="i in (1..2)"><template data-zt-render="\'row\', n: i"></template></ul>', ['tag'], $comboLoader);
$c1 = $combo->render(new ZtmlMap(), 'strict', Json::decode('{"tag":"A"}'));
$c2 = $combo->render(new ZtmlMap(), 'strict', Json::decode('{"tag":"B"}'));
$c1b = $combo->render(new ZtmlMap(), 'strict', Json::decode('{"tag":"A"}'));
check($c1 === '<ul><li>1:A</li></ul><ul><li>2:A</li></ul>', 'combo render 1', var_export($c1, true));
check($c2 === '<ul><li>1:B</li></ul><ul><li>2:B</li></ul>', 'combo render 2', var_export($c2, true));
check($c1b === $c1, 'combo render 1 again unchanged');

// ---- Random input with blocks/slots/JSON + a loader never crashes ---------

$blockFrags = [
    ' data-zt-fragment="x, a: 1"', ' data-zt-snippet="s"', ' data-zt-render="x"',
    " data-zt-render='ui/card'", " data-zt-render='list#row'", ' data-zt-slot',
    ' data-zt-slot="a, v: 1"', ' data-zt-fill="a"', ' data-zt-fill="a, v"',
    ' data-zt-json="x"', ' data-zt-json-merge="x"', ' type="application/json"',
    '<script type="application/json" data-zt-json-merge="x">{"a":1}</script>',
    '<script type="application/json" data-zt-json="x"></script>',
    "<!-- @layout 'ui/card' -->", "<!-- @assign a = 1 -->",
    ' data-zt-once="a"', ' data-zt-once="b"', ' data-zt-push="s"', ' data-zt-stack="s"',
    '<template data-zt-push="s">{{ x }}</template>', '<template data-zt-stack="s"></template>',
    '<template data-zt-push="s" data-zt-once="a"><i>1</i></template>',
    '<template data-zt-push="s"><template data-zt-push="t">2</template>3</template>',
];
$allFrags = array_merge($fragments, $blockFrags);
$randFileLoader = fn($p) => $files[$p] ?? ($p === 'ui/card' ? '<b data-zt-slot></b>' : null);
$blockCrashes = 0;
for ($i = 0; $i < 4000; $i++) {
    $template = '';
    $len = mt_rand(0, 12);
    for ($k = 0; $k < $len; $k++) {
        $template .= $allFrags[mt_rand(0, count($allFrags) - 1)];
    }
    $data = $dataSets[mt_rand(0, count($dataSets) - 1)];
    $mode = mt_rand(0, 1) === 0 ? 'strict' : 'lax';
    try {
        if (mt_rand(0, 3) === 0) {
            // Also exercise compileFile: the entry is the path "template".
            $entryLoader = function (string $p) use ($files, $template): ?string {
                if ($p === 'template') {
                    return $template;
                }
                return $files[$p] ?? ($p === 'ui/card' ? '<b data-zt-slot></b>' : null);
            };
            $compiled = Ztml::compileFile('template', $entryLoader, ['tag']);
        } else {
            $compiled = Ztml::compile($template, ['tag'], $randFileLoader);
        }
        Ztml::renderResult($compiled, $data, $mode, ['tag' => 't']);
    } catch (ZtmlError $e) {
        // expected
    } catch (Throwable $e) {
        $blockCrashes++;
        if ($blockCrashes <= 5) {
            $failures[] = 'block random crash: ' . get_class($e) . ': ' . $e->getMessage()
                . ' template=' . var_export($template, true);
        }
    }
}
check($blockCrashes === 0, 'random blocks/slots/JSON/once/push/stack never crash', "$blockCrashes crashes in 4000 runs");

// ---- Re-render one compiled template with once + stacks (nothing stays) ------

// One compiled template (files + $app + once + push/stack) rendered twice with
// different data: once keys and stack content must not stay in the template.
$comboStackFiles = ['part' => '<template data-zt-push="s" data-zt-once="p">{{ $app.tag }}</template>'];
$comboStack = Ztml::compile(
    '<!-- @props n --><template data-zt-stack="s"></template>|<b data-zt-once="k">{{ n }}</b><b data-zt-once="k">skip</b><template data-zt-render="\'part\'"></template><template data-zt-render="\'part\'"></template>',
    ['tag'],
    fn($p) => $comboStackFiles[$p] ?? null
);
$cs1 = $comboStack->renderResult(Json::decode('{"n":1}'), 'strict', Json::decode('{"tag":"A"}'));
$cs2 = $comboStack->renderResult(Json::decode('{"n":2}'), 'strict', Json::decode('{"tag":"B"}'));
$cs1b = $comboStack->renderResult(Json::decode('{"n":1}'), 'strict', Json::decode('{"tag":"A"}'));
check($cs1->output === 'A|<b>1</b>' && $cs1->stacks->count() === 0, 'once+stacks render 1', var_export([$cs1->output, $cs1->stacks->entries()], true));
check($cs2->output === 'B|<b>2</b>' && $cs2->stacks->count() === 0, 'once+stacks render 2 (fresh)', var_export([$cs2->output, $cs2->stacks->entries()], true));
check($cs1b->output === $cs1->output && $cs1b->stacks->count() === 0, 'once+stacks render 1 again unchanged');


// ---- U3: nesting limits and deep input never crash PHP (§4.1, §5.4, §7.2) ---

// Very deep JSON text (3 MB of '[') is a data error, not a stack overflow.
$deepJsonOk = false;
try {
    Json::decode(str_repeat('[', 3000000));
} catch (ZtmlDataError $e) {
    $deepJsonOk = str_contains($e->getMessage(), 'nested too deep');
}
check($deepJsonOk, 'U3 decodeJson 3MB of [ is a ZtmlDataError, no crash');

// 60,000 nested brackets / lookups in an expression hit the 100 limit while
// parsing, so they are a syntax-error instead of a segmentation fault (PHP-11).
$deepExprOk = false;
try {
    Ztml::render(Ztml::compile('{{ ' . str_repeat('[', 60000) . '1' . str_repeat(']', 60000) . ' }}'), []);
} catch (ZtmlError $e) {
    $deepExprOk = $e->toCodeLineColumn() === 'syntax-error 1:104';
}
check($deepExprOk, 'U3 60k nested brackets: syntax-error at the 101st, no crash');

$deepLookupOk = false;
try {
    Ztml::render(Ztml::compile('<!-- @props x -->{{ x' . str_repeat('[x', 60000) . '[0]' . str_repeat(']', 60000) . ' }}'), ['x' => []]);
} catch (ZtmlError $e) {
    $deepLookupOk = $e->toCodeLineColumn() === 'syntax-error 1:222';
}
check($deepLookupOk, 'U3 60k nested lookups: syntax-error at the 101st, no crash');

// A json-merge body with 3 MB of '[' is a compile syntax-error, not a crash.
$deepMergeOk = false;
try {
    Ztml::render(Ztml::compile('<script type="application/json" data-zt-json-merge="nil">{"a":' . str_repeat('[', 3000000) . '</script>'), []);
} catch (ZtmlError $e) {
    $deepMergeOk = $e->toCodeLineColumn() === 'syntax-error 1:162';
}
check($deepMergeOk, 'U3 json-merge 3MB of [: syntax-error, no crash');

// The boundary: 100 open brackets/not are allowed, the 101st is an error.
check(renderOk('{{ ' . str_repeat('(', 100) . '1' . str_repeat(')', 100) . ' }}', []) === '1', 'U3 100 groups allowed');
check(renderOk('{{ ' . str_repeat('not ', 100) . 'true }}', []) === 'true', 'U3 100 nots allowed');
check(renderOk('{{ ' . str_repeat('(', 101) . '1' . str_repeat(')', 101) . ' }}', []) === null, 'U3 101 groups rejected');
// A not counts toward the same limit as brackets.
check(renderOk('{{ ' . str_repeat('(', 100) . 'not true' . str_repeat(')', 100) . ' }}', []) === null, 'U3 not counts with brackets');


// ---- U5: own checks ---------------------------------------------------------

// An attribute without a value in a <noscript> is kept byte for byte, and the
// interpolations in the other attributes are still processed (e6dd533 fixed a
// "printed the raw template" bug here).
check(renderOk('<noscript><img hidden></noscript>', []) === '<noscript><img hidden></noscript>', 'U5 noscript valueless attribute kept');
check(renderOk('<!-- @props x --><noscript><img hidden src="{{ x }}"></noscript>', ['x' => 'a']) === '<noscript><img hidden src="a"></noscript>', 'U5 noscript valueless attribute beside an interpolation');
check(renderOk('<!-- @props x --><noscript><iframe allowfullscreen src="{{ x }}"></iframe></noscript>', ['x' => '/a']) === '<noscript><iframe allowfullscreen src="/a"></iframe></noscript>', 'U5 noscript iframe valueless attribute');
check(renderOk('<!-- @props x --><noscript><img hidden disabled alt="{{ x }}"></noscript>', ['x' => 'a']) === '<noscript><img hidden disabled alt="a"></noscript>', 'U5 noscript several valueless attributes');

// </ſcript> (U+017F long s) is not an end tag: names fold ASCII case only, so it
// is ordinary content inside <script>/<style> and the real end tag still closes it.
$longS = "\u{017F}";
check(renderOk('<script></' . $longS . 'cript></script>', []) === '<script></' . $longS . 'cript></script>', 'U5 long-s fake script end tag is content');
check(renderOk('<script>"</' . $longS . 'cript>"</script>', []) === '<script>"</' . $longS . 'cript>"</script>', 'U5 long-s fake end tag in quotes');
check(renderOk('<style></' . $longS . 'tyle></style>', []) === '<style></' . $longS . 'tyle></style>', 'U5 long-s fake style end tag is content');
check(renderOk('<script></script' . $longS . '></script>', []) === '<script></script' . $longS . '></script>', 'U5 long-s after the name is not the end tag');
// A standalone </ſcript> is '</' followed by a non-letter: a syntax-error (§6.1).
check(renderError('</' . $longS . 'cript>', []) === 'syntax-error 1:1', 'U5 standalone long-s end tag is a syntax-error');
// {{ }} after the fake end tag is still inside raw text, so it is an error.
check(renderError('<script></' . $longS . 'cript>{{ x }}</script>', []) === 'invalid-interpolation 1:18', 'U5 interpolation after long-s fake end tag');

// uniq keeps the first occurrence of each distinct value; identity matches equals
// (types distinct, maps order-independent, lists order-dependent, -0 == 0).
$uniqXs = [1, '1', 1.0, true, 'true', null, ['a' => 1, 'b' => [2]], ['b' => [2], 'a' => 1], [1, 2], [2, 1], [1, 2], 0, -0.0, [], new stdClass()];
$uniqOut = renderOk('<!-- @props x -->{{ x | uniq | json }}', ['x' => $uniqXs]);
check($uniqOut === '[1,&#34;1&#34;,true,&#34;true&#34;,null,{&#34;a&#34;:1,&#34;b&#34;:[2]},[1,2],[2,1],0,[],{}]', 'U5 uniq identity matches equals', var_export($uniqOut, true));

// None of these may be quadratic (PHP-4 uniq, PHP-10 long values). The bounds are
// far above the linear time but far below the old quadratic time.
$big = str_repeat('a', 1000000);
$t0 = microtime(true);
Ztml::render(Ztml::compile('<!-- @props x --><p title="{{ x }}">x</p>'), ['x' => $big]);
check(microtime(true) - $t0 < 1.0, 'U5 1 MB value in an attribute is linear');
$t0 = microtime(true);
Ztml::render(Ztml::compile('<!-- @props x --><a href="{{ x }}">x</a>'), ['x' => $big]);
check(microtime(true) - $t0 < 2.0, 'U5 1 MB value in a URL is linear');
$maps = [];
for ($i = 0; $i < 50000; $i++) {
    $maps[] = ['a' => $i % 1000, 'b' => [$i % 1000]];
}
$t0 = microtime(true);
$uniqSize = Ztml::render(Ztml::compile('<!-- @props xs -->{{ xs | uniq | size }}'), ['xs' => $maps]);
check($uniqSize === '1000' && microtime(true) - $t0 < 4.0, 'U5 uniq on 50,000 maps is linear', var_export([$uniqSize, microtime(true) - $t0], true));
$t0 = microtime(true);
Ztml::render(Ztml::compile('<!-- @props x -->' . str_repeat('{{ x }}&amp;', 10000)), ['x' => 'a']);
check(microtime(true) - $t0 < 2.0, 'U5 10,000 {{ x }}&amp; in text is linear');
// The original PHP-4 repro: split a long string, then uniq.
$t0 = microtime(true);
$tagCount = Ztml::render(Ztml::compile('<!-- @props s -->{{ s | split: "," | uniq | size }}'), ['s' => implode(',', array_fill(0, 10000, 'tag'))]);
check($tagCount === '1' && microtime(true) - $t0 < 2.0, 'U5 split+uniq on 10,000 tags is linear', var_export([$tagCount, microtime(true) - $t0], true));

// ---- H. Fixes before 0.3.0 (.tmp/BUGS-php.md) ------------------------------

// PHP-1: a property may be named with digits only; its key is still text.
$numericName = new stdClass();
$numericName->{'0'} = 'zero';
$numericName->{'12'} = 'twelve';
check(renderOk('<!-- @props o -->{{ o["0"] }} {{ o["12"] }}', ['o' => $numericName]) === 'zero twelve', 'H1 numeric property names');
check(renderOk('<!-- @props o -->{{ o["12"] }}', ['o' => (object) ['a', 12 => 'x']]) === 'x', 'H1 list cast to an object');

// PHP-12: a property that can only be set has no value to read.
$setOnly = new class {
    public string $a { set(string $v) { } }
};
dataErr('H12 set-only property', fn() => Host::bind($setOnly), 'can only be set, not read');

// PHP-5: numbers print like JavaScript (§6.6), whatever the ini settings say.
$powers = [[2.0 ** 53, '9007199254740992'], [2.0 ** 63, '9223372036854776000'], [2.0 ** 69, '590295810358705700000'],
    [2.0 ** 70, '1.1805916207174113e+21'], [2.0 ** -20, '9.5367431640625e-7'], [2.0 ** -1074, '5e-324'],
    [2.0 ** 1023, '8.98846567431158e+307'], [1e21, '1e+21'], [1e20, '100000000000000000000'], [0.1 + 0.2, '0.30000000000000004'],
    [5e-7, '5e-7'], [0.000001, '0.000001'], [-0.0, '0'], [123456789.125, '123456789.125']];
foreach (['-1', '5', '17'] as $precision) {
    $before = [ini_set('precision', $precision), ini_set('serialize_precision', $precision)];
    foreach ($powers as [$number, $want]) {
        $got = \Ztml\Number::toString($number);
        check($got === $want, "H5 number $want with precision $precision", $got);
    }
    ini_set('precision', $before[0]);
    ini_set('serialize_precision', $before[1]);
}

// PHP-6: a final sigma depends on the letters around it; the fast path must keep that.
foreach (['ΟΔΟΣ' => 'οδος', 'ΟΔΟΣ ΣΑΣ' => 'οδος σας', 'Σ' => 'σ', 'ΑΣ.' => 'ας.', "ΑΣ'Α" => "ασ'α", 'ΑΣ1' => 'ας1', 'İ' => "i\u{307}"] as $upper => $lower) {
    $got = \Ztml\Unicode::downcase($upper);
    check($got === $lower, "H6 lower case of $upper", $got);
}

// PHP-3: a file that isn't valid UTF-8 is an error in the template, at the first bad byte.
foreach (["a\xFF" => '1:2', "ab\n\xC3" => '2:1', "\xED\xA0\x80" => '1:1', "é\xC0\xAF" => '1:2', "{{ nope }}\xF5" => '1:11'] as $bytes => $at) {
    check(renderError($bytes, []) === "syntax-error $at", 'H3 invalid UTF-8 ' . bin2hex($bytes), (string) renderError($bytes, []));
}

// PHP-10: a big page compiles in time that grows with its size, not with its square.
// Before the fix these took from 2 to 40 seconds each.
$numbered = function (string $part, int $n): string {
    $all = '';
    for ($i = 0; $i < $n; $i++) {
        $all .= str_replace('#', (string) $i, $part);
    }
    return $all;
};
$shapes = [
    'unclosed <p>' => str_repeat('<p>', 20000),
    'values in a title' => '<title>' . str_repeat('{{ 1 }} ', 4000) . '</title>',
    'assign on one line' => $numbered('<!-- @assign a# = 1 -->{{ a# }}', 4000),
    'assign on lines' => $numbered("<!-- @assign a# = 1 -->\n<p>{{ a# }}</p>\n", 4000),
    'directives and text' => str_repeat('<b data-zt-if="true">x</b> {{ 1 }} y', 4000),
    'directives and statements' => str_repeat("<b data-zt-if=\"true\"><!-- @assign a = 1 -->x</b>\n", 4000),
    'attributes' => '<p' . $numbered(' a#="{{ 1 }}"', 4000) . '></p>',
    'attributes and a directive' => '<p data-zt-if="true"' . $numbered(' a#="{{ 1 }}"', 4000) . '></p>',
];
foreach ($shapes as $name => $template) {
    $t0 = microtime(true);
    Ztml::render(Ztml::compile($template), []);
    $took = microtime(true) - $t0;
    check($took < 2.0, "H10 $name is linear", round($took, 2) . ' s');
}

// PHP-6: a text of 7 MB goes through every filter within PHP's normal 128 MB.
$bigText = <<<'PHP'
    require $argv[1];
    $data = ['x' => str_repeat("Aé \"b\"\n", 700000)];
    foreach (['json | size', 'upcase | size', 'downcase | size', 'capitalize | size', 'truncate: 9', 'slice: 2, 3 | size', 'replace: "", "" | size', 'size'] as $f) {
        Ztml\Ztml::render(Ztml\Ztml::compile("<!-- @props x -->{{ x | $f }}"), $data);
    }
    echo 'fine';
    PHP;
exec(escapeshellarg(PHP_BINARY) . ' -d memory_limit=128M -r ' . escapeshellarg($bigText) . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/ztml.php') . ' 2>&1', $bigOut);
check($bigOut === ['fine'], 'H6 7 MB of text within 128 MB', substr(implode(' ', $bigOut), 0, 300));

// ---- Views and Cache ------------------------------------------------------

$dir = sys_get_temp_dir() . '/ztml-test-' . bin2hex(random_bytes(6));
$views = "$dir/views";
$stored = "$dir/new/cache"; // doesn't exist yet
mkdir("$views/ui", 0777, true);
$removeFolder = static function (string $folder) use (&$removeFolder): void {
    foreach (array_diff(scandir($folder), ['.', '..']) as $name) {
        is_dir("$folder/$name") ? $removeFolder("$folder/$name") : unlink("$folder/$name");
    }
    rmdir($folder);
};

file_put_contents("$views/layout.html", '<!-- @props title --><h1>{{ title }}</h1><main data-zt-slot></main>');
file_put_contents("$views/home.html", "<!-- @props posts -->\n<!-- @layout 'layout', title: \$app.site -->\n"
    . '<p data-zt-for="post in posts" data-zt-fragment="row, post">{{ post }}</p>');
$site = new Views($views, $stored, ['site' => 'Mine']);
$first = $site->render('home', ['posts' => ['a', 'b']]);
check(str_contains($first, '<h1>Mine</h1>') && str_contains($first, '<p>a</p>'), 'Views renders a file, its layout and $app', $first);
$count = count(glob("$stored/*"));
check($count === 2, 'one stored file per template, nothing else', (string) $count);
check($site->render('home', ['posts' => ['a', 'b']]) === $first && count(glob("$stored/*")) === 2, 'Views renders the same from the cache');
check($site->render('home', ['post' => 'c'], block: 'row') === '<p>c</p>', 'Views renders one block');
check($site->renderResult('home', ['posts' => []])->stacks->count() === 0, 'Views renderResult');
check((new Views($views, null, ['site' => 'Mine']))->render('home', ['posts' => ['a', 'b']]) === $first, 'Views without a cache');

// The page didn't change, but its layout did: same size, same time.
$time = filemtime("$views/layout.html");
file_put_contents("$views/layout.html", '<!-- @props title --><h2>{{ title }}</h2><main data-zt-slot></main>');
touch("$views/layout.html", $time);
check(str_contains($site->render('home', ['posts' => []]), '<h2>Mine</h2>'), 'a changed layout is used at once');

// Another set of $app keys is another compile: this one has no "site".
try {
    (new Views($views, $stored, ['user' => 1]))->render('home', ['posts' => []]);
    check(false, 'the $app keys are part of what is stored');
} catch (ZtmlError $e) {
    check(str_contains($e->getMessage(), ' in home at 2:'), 'the $app keys are part of what is stored', $e->getMessage());
}

// Checks between files also run for stored files.
rename("$views/layout.html", "$views/ui/layout.html");
try {
    $site->render('home', ['posts' => []]);
    check(false, 'a deleted layout is an error');
} catch (ZtmlError $e) {
    check($e->toConformance() === 'unknown-block 2:14 home', 'a deleted layout is an error', $e->toConformance());
}

$count = count(glob("$stored/*"));
file_put_contents("$views/broken.html", '{{ nope }}');
for ($i = 0; $i < 2; $i++) {
    try {
        $site->render('broken');
        check(false, 'a broken template is an error each time');
    } catch (ZtmlError $e) {
        check($e->toConformance() === 'undeclared-variable 1:4 broken', 'a broken template is an error each time', $e->toConformance());
    }
}
check(count(glob("$stored/*")) === $count, 'a broken template is not stored');

foreach (['missing' => \RuntimeException::class, '../views/home' => \InvalidArgumentException::class] as $path => $class) {
    try {
        $site->render($path);
        check(false, "Views rejects $path");
    } catch (\Exception $e) {
        check($e::class === $class, "Views rejects $path", $e::class);
    }
}
try {
    new Views("$dir/nowhere");
    check(false, 'Views needs an existing folder');
} catch (\InvalidArgumentException $e) {
    check(true, 'Views needs an existing folder');
}
// As frameworks do: leave errors silenced by @ alone.
set_error_handler(static fn(int $severity): bool => (error_reporting() & $severity) === 0);
try {
    (new Views($views, "$views/broken.html/cache"))->render('ui/layout', ['title' => 'x']);
    check(false, 'a cache folder that can\'t be made is an error');
} catch (\RuntimeException $e) {
    check(str_contains($e->getMessage(), 'cache folder'), 'a cache folder that can\'t be made is an error', $e->getMessage());
}
restore_error_handler();

// What comes back is exactly what was stored, whatever php.ini says.
$cache = new Cache($stored);
$values = [0.1 + 0.2, 1.0, -0.0, 1e100, 5e-324, 7, "a'b\\c\0d\r\n\$x?>", null, true, 'k' => [], "\0k" => ['1' => 'x'],
    'map' => new ZtmlMap([['1', 0.1], ['__proto__', new ZtmlList([1.0, new ZtmlMap()])]])];
$precision = ini_set('serialize_precision', '5');
$cache->set('values', [], $values);
ini_set('serialize_precision', $precision);
check(serialize($cache->get('values', [])) === serialize($values), 'values survive the cache');

// PHP can't parse arrays nested this deep, so this template is compiled each time.
file_put_contents("$views/deep.html", '<!-- @props x -->' . str_repeat('<b data-zt-if="x">', 3000) . str_repeat('</b>', 3000));
$deep = $site->render('deep', ['x' => true]);
check($site->render('deep', ['x' => true]) === $deep, 'a very deep template still renders with a cache');

// Every template of the suite, compiled and then read back.
$compared = 0;
foreach (glob(dirname(__DIR__, 3) . '/tests/*/*/template.html') as $file) {
    $folder = dirname($file);
    $loader = static fn(string $path): ?string => is_file("$folder/$path.html") ? file_get_contents("$folder/$path.html") : null;
    $keys = is_file("$folder/app.json") ? array_map(fn($entry) => $entry[0], Json::decode(file_get_contents("$folder/app.json"))->entries()) : [];
    try {
        $plain = serialize(Ztml::compileFile('template', $loader, $keys));
    } catch (ZtmlError) {
        continue;
    }
    Ztml::compileFile('template', $loader, $keys, $cache);
    $compared++;
    if (serialize(Ztml::compileFile('template', $loader, $keys, $cache)) !== $plain) {
        check(false, 'the cache changes nothing', $folder);
    }
}
check($compared > 500, 'the suite was read back from the cache', (string) $compared);

// ---- Plugins (§9): compile-time vs render-time, cache key, validation -----

$pCalls = 0;
$boxPlugin = new Plugin(
    on: ['data-box'],
    with: ['class', 'style'],
    run: static function (string $tag, array $attrs) use (&$pCalls): array {
        $pCalls++;
        $out = [];
        if (isset($attrs['class'])) {
            $out['class'] = $attrs['class'];
        }
        if (isset($attrs['style'])) {
            $out['style'] = $attrs['style'];
        }
        if (($attrs['data-box'] ?? null) === 'p=4') {
            $out['class'] = isset($out['class']) ? $out['class'] . ' p' : 'p';
            $out['style'] = '--p: 4;' . (isset($out['style']) ? ' ' . $out['style'] : '');
        }
        return $out;
    },
    version: '1',
);

// Ordinary static tag: runs once at compile time, 0 times at render time.
$pCalls = 0;
$pt = Ztml::compile('<div data-box="p=4"></div>', plugins: [$boxPlugin]);
check($pCalls === 1, 'plugin static compile-time called once', (string) $pCalls);
check(Ztml::render($pt) === '<div class="p" style="--p: 4;"></div>', 'plugin static output');
check(Ztml::render($pt) === '<div class="p" style="--p: 4;"></div>', 'plugin static output 2');
check($pCalls === 1, 'plugin static not re-run on render', (string) $pCalls);

// Dynamic unwatched attr alongside static plugin attr: still compile-time!
$pCalls = 0;
$pt = Ztml::compile('<!-- @props id --><div id="{{ id }}" data-box="p=4"></div>', plugins: [$boxPlugin]);
check($pCalls === 1, 'plugin mixed unwatched compile-time called once', (string) $pCalls);
check(Ztml::render($pt, ['id' => 'a']) === '<div id="a" class="p" style="--p: 4;"></div>', 'plugin mixed unwatched output');
check($pCalls === 1, 'plugin mixed unwatched not re-run on render', (string) $pCalls);

// Directive element with static plugin attr: still compile-time!
$pCalls = 0;
$pt = Ztml::compile('<!-- @props show --><div data-zt-if="show" data-box="p=4"></div>', plugins: [$boxPlugin]);
check($pCalls === 1, 'plugin directive static compile-time called once', (string) $pCalls);
check(Ztml::render($pt, ['show' => false]) === '', 'plugin directive static hidden');
check(Ztml::render($pt, ['show' => true]) === '<div class="p" style="--p: 4;"></div>', 'plugin directive static shown');
check($pCalls === 1, 'plugin directive static not re-run on render', (string) $pCalls);

// Dynamic watched attr: 0 calls at compile time, runs per render when triggered.
$pCalls = 0;
$pt = Ztml::compile('<!-- @props show, v --><div data-zt-if="show" data-zt-bind:data-box="v"></div>', plugins: [$boxPlugin]);
check($pCalls === 0, 'plugin dynamic not run at compile time', (string) $pCalls);
check(Ztml::render($pt, ['show' => false, 'v' => 'p=4']) === '', 'plugin dynamic skipped when if false');
check($pCalls === 0, 'plugin dynamic not called when if false', (string) $pCalls);
check(Ztml::render($pt, ['show' => true, 'v' => false]) === '<div></div>', 'plugin dynamic falsy bind');
check($pCalls === 0, 'plugin dynamic not called when bind false', (string) $pCalls);
check(Ztml::render($pt, ['show' => true, 'v' => 'p=4']) === '<div class="p" style="--p: 4;"></div>', 'plugin dynamic render');
check($pCalls === 1, 'plugin dynamic called once on triggered render', (string) $pCalls);

// Isolation: plugin never sees unwatched attributes.
$seenKeys = null;
$isoPlugin = new Plugin(
    on: ['data-u'],
    with: ['class'],
    run: static function (string $tag, array $attrs) use (&$seenKeys): array {
        $seenKeys = array_keys($attrs);
        return $attrs;
    },
    version: '1',
);
Ztml::compile('<a id="x" href="/y" data-secret="z" class="c" data-u="p=1"></a>', plugins: [$isoPlugin]);
check($seenKeys === ['class', 'data-u'], 'plugin isolation keys', json_encode($seenKeys));

// Cache key includes plugin version, on, and with.
$pCacheDir = $dir . '/pcache';
$pViewsDir = $dir . '/pviews';
mkdir($pViewsDir, 0777, true);
file_put_contents("$pViewsDir/p.html", '<div data-box="x"></div>');
file_put_contents("$pViewsDir/d.html", '<!-- @props v --><div data-zt-bind:data-box="v"></div>');
$v1Calls = 0;
$pV1 = new Plugin(
    on: ['data-box'],
    with: ['class'],
    run: static function (string $t, array $a) use (&$v1Calls): array {
        $v1Calls++;
        return ['class' => 'v1-' . ($a['data-box'] ?? '')];
    },
    version: '1',
);
$pV2 = new Plugin(
    on: ['data-box'],
    with: ['class'],
    run: static fn(string $t, array $a): array => ['class' => 'v2-' . ($a['data-box'] ?? '')],
    version: '2',
);
$site1 = new Views($pViewsDir, $pCacheDir, plugins: [$pV1]);
check($site1->render('p') === '<div class="v1-x"></div>' && $v1Calls === 1, 'plugin cache miss compiles');
check($site1->render('p') === '<div class="v1-x"></div>' && $v1Calls === 1, 'plugin cache hit skips compile-time run');
$site2 = new Views($pViewsDir, $pCacheDir, plugins: [$pV2]);
check($site2->render('p') === '<div class="v2-x"></div>', 'plugin version invalidates cache');
check($site1->render('d', ['v' => 'y']) === '<div class="v1-y"></div>', 'cached dynamic template runs live plugin v1');
check($site2->render('d', ['v' => 'y']) === '<div class="v2-y"></div>', 'cached dynamic template runs live plugin v2');

// Validation errors.
$badPlugins = [
    static fn() => new Plugin(on: [], run: static fn() => [], version: '1'),
    static fn() => new Plugin(on: ['data-u'], run: static fn() => [], version: ''),
    static fn() => new Plugin(on: ['data u'], run: static fn() => [], version: '1'),
    static fn() => new Plugin(on: ['data-zt-foo'], run: static fn() => [], version: '1'),
    static fn() => new Plugin(on: ['data-u'], with: ['DATA-ZT-BAR'], run: static fn() => [], version: '1'),
    static fn() => new Plugin(on: ['a=b'], run: static fn() => [], version: '1'),
    static fn() => new Plugin(on: ["\xff"], run: static fn() => [], version: '1'),
];
foreach ($badPlugins as $bi => $factory) {
    $threw = false;
    try {
        $factory();
    } catch (\InvalidArgumentException) {
        $threw = true;
    }
    check($threw, "invalid plugin config #$bi rejected");
}

$threwUndeclared = false;
try {
    Ztml::compile('<div data-u="1"></div>', plugins: [
        new Plugin(on: ['data-u'], run: static fn() => ['onclick' => 'alert(1)'], version: '1'),
    ]);
} catch (\LogicException) {
    $threwUndeclared = true;
}
check($threwUndeclared, 'plugin returning undeclared attribute rejected');

$threwType = false;
try {
    Ztml::compile('<div data-u="1"></div>', plugins: [
        new Plugin(on: ['data-u'], run: static fn() => ['data-u' => 42], version: '1'),
    ]);
} catch (\LogicException) {
    $threwType = true;
}
check($threwType, 'plugin returning invalid value type rejected');

// Returning a modified map/list is a host error (§9.4).
$threwModMap = false;
try {
    $mt = Ztml::compile('<!-- @props x --><div data-zt-bind:data-u="x"></div>', plugins: [
        new Plugin(on: ['data-u'], run: static fn() => ['data-u' => ['a' => false]], version: '1'),
    ]);
    Ztml::render($mt, ['x' => ['a' => true]]);
} catch (\LogicException) {
    $threwModMap = true;
}
check($threwModMap, 'plugin returning modified map rejected');

// Duplicate with attribute: removed when first removed, kept when first edited (§9.2).
$dropPlugin = new Plugin(on: ['data-drop'], with: ['class'], run: static fn() => [], version: '1');
$dt = Ztml::compile('<p class="a" class="b" data-drop></p>', plugins: [$dropPlugin]);
check(Ztml::render($dt) === '<p></p>', 'plugin removes duplicate with when first removed');

$editPlugin = new Plugin(
    on: ['data-edit'],
    with: ['class'],
    run: static fn(string $t, array $a): array => isset($a['class']) ? ['class' => $a['class'] . ' x'] : [],
    version: '1',
);
$et = Ztml::compile('<p class="a" class="b" data-edit></p>', plugins: [$editPlugin]);
check(Ztml::render($et) === '<p class="a x" class="b"></p>', 'plugin keeps duplicate with when first edited');

$removeFolder($dir);

// ---- Host filters (§10) ---------------------------------------------------

$hfFns = [
    'url' => static fn(string $p): string => 'https://example.test' . ($p === '' || $p[0] === '/' ? $p : '/' . $p),
    'asset' => static fn(string $p): string => '/static' . ($p === '' || $p[0] === '/' ? $p : '/' . $p) . '?v=1',
    't' => static fn(string $s, array $params): string => $s,
];

// Invalid filter names at compile time are host errors.
foreach (['route', 'custom', '', 'URL', 123] as $bad) {
    $threw = false;
    try {
        Ztml::compile('ok', filters: [$bad]);
    } catch (\InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'host filter invalid compile name rejected: ' . var_export($bad, true));
}

// Duplicate filter names at compile time are allowed and deduplicated.
$hfDup = Ztml::compile("{{ '/a' | url }} {{ 'hi' | t }}", filters: ['t', 'url', 'url']);
check(
    Ztml::render($hfDup, filters: $hfFns) === 'https://example.test/a hi',
    'host filter duplicate compile names allowed',
);

// Missing, null or non-callable render-time filter fails upfront even if unreachable.
$hfUnreach = Ztml::compile("<p data-zt-if=\"false\">{{ '/a' | url }}</p>", filters: ['url', 't']);
foreach ([
    'none' => [],
    'missing t' => ['url' => $hfFns['url']],
    'null url' => ['url' => null, 't' => $hfFns['t']],
    'non-callable url' => ['url' => 'not-a-callable-xyz', 't' => $hfFns['t']],
    'unknown extra' => ['url' => $hfFns['url'], 't' => $hfFns['t'], 'route' => $hfFns['url']],
] as $label => $rf) {
    $threw = false;
    try {
        Ztml::render($hfUnreach, filters: $rf);
    } catch (\InvalidArgumentException) {
        $threw = true;
    }
    check($threw, 'host filter bad render filters rejected upfront: ' . $label);
}

// Extra valid callable for non-enabled filter is ignored.
$hfOnlyT = Ztml::compile("{{ 'ok' | t }}", filters: ['t']);
check(
    Ztml::render($hfOnlyT, filters: [
        'url' => static fn(): string => throw new \RuntimeException('must not run'),
        'asset' => static fn(): string => throw new \RuntimeException('must not run'),
        't' => static fn(string $s, array $p): string => 'T:' . $s,
    ]) === 'T:ok',
    'host filter extra non-enabled callable ignored',
);

// Re-rendering one compiled template with different callables gives independent results.
$hfReuse = Ztml::compile("{{ '/x' | url }} {{ 'hi' | t }}", filters: ['url', 't']);
check(
    Ztml::render($hfReuse, filters: [
        'url' => static fn(string $p): string => 'https://a.test' . $p,
        't' => static fn(string $s, array $p): string => 'EN:' . $s,
    ]) === 'https://a.test/x EN:hi',
    'host filter reuse render 1',
);
check(
    Ztml::render($hfReuse, filters: [
        'url' => static fn(string $p): string => 'https://b.test' . $p,
        't' => static fn(string $s, array $p): string => 'FR:' . $s,
    ]) === 'https://b.test/x FR:hi',
    'host filter reuse render 2',
);

// t receives float numbers and [] when omitted.
$hfSeenEmpty = false;
$hfSeenFloat = null;
$hfT = Ztml::compile("{{ 'a' | t }}|{{ 'b' | t: { n: 2 } }}", filters: ['t']);
Ztml::render($hfT, filters: [
    't' => static function (string $s, array $params) use (&$hfSeenEmpty, &$hfSeenFloat): string {
        if ($s === 'a') {
            $hfSeenEmpty = ($params === []);
        } else {
            $hfSeenFloat = $params['n'] ?? null;
        }
        return $s;
    },
]);
check($hfSeenEmpty, 'host filter t receives empty array when omitted');
check($hfSeenFloat === 2.0, 'host filter t receives float number not string');

// Non-string return and invalid UTF-8 return are host errors (LogicException, not ZtmlError).
foreach ([
    'int' => static fn(): int => 42,
    'null' => static fn(): null => null,
    'invalid utf8' => static fn(): string => "\xFF\xFE",
] as $label => $badFn) {
    $threwHost = false;
    try {
        Ztml::render(Ztml::compile("{{ '/a' | url }}", filters: ['url']), filters: ['url' => $badFn]);
    } catch (\LogicException) {
        $threwHost = true;
    } catch (ZtmlError) {
        $threwHost = false;
    }
    check($threwHost, 'host filter bad return throws LogicException: ' . $label);
}

// Thrown Exception becomes ZtmlError value-error preserving previous.
$origEx = new \RuntimeException('boom');
$caughtPrev = null;
$caughtConf = '';
try {
    Ztml::render(Ztml::compile("{{ '/a' | url }}", filters: ['url']), filters: [
        'url' => static function () use ($origEx): string {
            throw $origEx;
        },
    ]);
} catch (ZtmlError $e) {
    $caughtConf = $e->toConformance();
    $caughtPrev = $e->getPrevious();
}
check($caughtConf === 'value-error 1:11' && $caughtPrev === $origEx, 'host filter Exception -> value-error preserving previous');

// Thrown PHP Error (e.g. TypeError / Error) is NEVER caught.
$caughtRawErr = false;
try {
    Ztml::render(Ztml::compile("{{ '/a' | url }}", filters: ['url']), filters: [
        'url' => static function (): string {
            throw new \TypeError('fatal host error');
        },
    ]);
} catch (\TypeError) {
    $caughtRawErr = true;
}
check($caughtRawErr, 'host filter PHP Error propagates uncaught');

// Cache key: distinct per filter set, identical across order/duplicates.
$hfDir = sys_get_temp_dir() . '/ztml-hf-test-' . bin2hex(random_bytes(6));
mkdir($hfDir . '/views', 0777, true);
mkdir($hfDir . '/cache', 0777, true);
file_put_contents($hfDir . '/views/page.html', "{{ '/a' | url }}");
$hfLoader = static function (string $p) use ($hfDir): ?string {
    $f = $hfDir . '/views/' . $p . '.html';
    return is_file($f) ? (string) file_get_contents($f) : null;
};
$hfCache = new Cache($hfDir . '/cache');
$countCacheFiles = static fn(): int => count(glob($hfDir . '/cache/*.php') ?: []);

Ztml::compileFile('page', $hfLoader, cache: $hfCache, filters: ['url', 't']);
$after1 = $countCacheFiles();
Ztml::compileFile('page', $hfLoader, cache: $hfCache, filters: ['t', 'url', 'url']);
$after2 = $countCacheFiles();
Ztml::compileFile('page', $hfLoader, cache: $hfCache, filters: ['url']);
$after3 = $countCacheFiles();
$hfEmptyErr = false;
try {
    Ztml::compileFile('page', $hfLoader, cache: $hfCache, filters: []);
} catch (ZtmlError $e) {
    $hfEmptyErr = $e->errorCode === 'unknown-filter';
}
file_put_contents($hfDir . '/views/plain.html', 'ok');
Ztml::compileFile('plain', $hfLoader, cache: $hfCache, filters: ['url']);
$afterPlain1 = $countCacheFiles();
Ztml::compileFile('plain', $hfLoader, cache: $hfCache, filters: []);
$afterPlain2 = $countCacheFiles();
check($after1 === 1, 'host filter cache writes 1 file');
check($after2 === 1, 'host filter cache reuses file for reordered/duplicate filter names');
check($after3 === 2, 'host filter cache separates different filter set');
check($hfEmptyErr, 'host filter cache does not reuse compiled file when filter disabled');
check($afterPlain2 === $afterPlain1 + 1, 'host filter cache separates empty filter set');

// Cached template still requires render-time callables.
$hfCached = Ztml::compileFile('page', $hfLoader, cache: $hfCache, filters: ['url', 't']);
$threwMissing = false;
try {
    Ztml::render($hfCached);
} catch (\InvalidArgumentException) {
    $threwMissing = true;
}
check($threwMissing, 'host filter cached template still requires render-time callables');

// Views with filters (with cache and plugins).
$hfViewsBad = false;
try {
    new Views($hfDir . '/views', filters: ['route' => $hfFns['url']]);
} catch (\InvalidArgumentException) {
    $hfViewsBad = true;
}
check($hfViewsBad, 'Views rejects invalid host filter name');

$hfViewsBadCb = false;
try {
    new Views($hfDir . '/views', filters: ['url' => 'nope']);
} catch (\InvalidArgumentException) {
    $hfViewsBadCb = true;
}
check($hfViewsBadCb, 'Views rejects non-callable host filter');

$hfViews = new Views($hfDir . '/views', $hfDir . '/cache', filters: $hfFns);
check($hfViews->render('page') === 'https://example.test/a', 'Views renders with host filters and cache');
check($hfViews->renderResult('page')->output === 'https://example.test/a', 'Views renderResult with host filters and cache');

$removeFolder($hfDir);

// ---- Report ---------------------------------------------------------------

echo "Engine tests: $passed passed, $failed failed\n";
if ($failures !== []) {
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);