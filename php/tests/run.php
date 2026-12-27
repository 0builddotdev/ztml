<?php

declare(strict_types=1);

/**
 * Conformance runner (PORTING.md). Plain PHP, no dependencies.
 *
 *   php php/tests/run.php [group]
 *
 * Reads every tests/<group>/<case>/ as raw bytes, decodes data.json with the
 * ztml decoder users get, compiles then renders, and compares bytes (or the
 * "code line:column" error form). Fails if it finds no cases. Prints passed
 * and failed counts per group and exits non-zero if any case fails.
 */

require dirname(__DIR__) . '/ztml.php';

use Ztml\Json;
use Ztml\Number;
use Ztml\Plugin;
use Ztml\Ztml;
use Ztml\ZtmlError;

/** Conformance test plugins (SPEC §9.6). */
function testPlugin(string $name): Plugin
{
    if ($name === 'box') {
        return new Plugin(
            on: ['data-box', 'data-flag'],
            with: ['class', 'style'],
            run: static function (string $tag, array $attrs): array {
                $out = [];
                foreach ($attrs as $k => $v) {
                    if ($k === 'class' || $k === 'style') {
                        $out[$k] = $v;
                    }
                }
                if (array_key_exists('data-box', $attrs)) {
                    $classes = [];
                    $styles = [];
                    $addString = static function (string $s) use (&$classes, &$styles): void {
                        foreach (explode(' ', $s) as $tok) {
                            if ($tok === '') {
                                continue;
                            }
                            $eq = strpos($tok, '=');
                            if ($eq !== false) {
                                $k = substr($tok, 0, $eq);
                                $v = substr($tok, $eq + 1);
                                $classes[] = $k;
                                $styles[] = '--' . $k . ': ' . $v . ';';
                            } else {
                                $classes[] = $tok;
                            }
                        }
                    };
                    $box = $attrs['data-box'];
                    if ($box === true) {
                        $classes[] = 'box';
                    } elseif (is_string($box)) {
                        $addString($box);
                    } elseif (is_array($box) && array_is_list($box)) {
                        foreach ($box as $item) {
                            if (is_string($item)) {
                                $addString($item);
                            } elseif (is_float($item) || is_int($item)) {
                                $classes[] = Number::toString((float) $item);
                            }
                        }
                    } elseif (is_array($box)) {
                        foreach ($box as $k => $v) {
                            $k = (string) $k;
                            if ($v === true) {
                                $classes[] = $k;
                            } elseif (is_string($v) && $v !== '') {
                                $classes[] = $k;
                                $styles[] = '--' . $k . ': ' . $v . ';';
                            } elseif (is_float($v) || is_int($v)) {
                                $classes[] = $k;
                                $styles[] = '--' . $k . ': ' . Number::toString((float) $v) . ';';
                            }
                        }
                    }
                    if ($classes !== []) {
                        $joined = implode(' ', $classes);
                        $existing = $out['class'] ?? null;
                        $out['class'] = (is_string($existing) && $existing !== '') ? $existing . ' ' . $joined : $joined;
                    }
                    if ($styles !== []) {
                        $joined = implode(' ', $styles);
                        $existing = $out['style'] ?? null;
                        $out['style'] = (is_string($existing) && $existing !== '') ? $joined . ' ' . $existing : $joined;
                    }
                }
                if (array_key_exists('data-flag', $attrs)) {
                    $flag = $attrs['data-flag'];
                    if ($tag === 'z-widget') {
                        if (is_array($flag) && !array_is_list($flag)) {
                            $parts = [];
                            foreach ($flag as $k => $v) {
                                if (is_string($v) && $v !== '') {
                                    $parts[] = $k . ': ' . $v;
                                }
                            }
                            if ($parts !== []) {
                                $out['data-flag'] = implode('; ', $parts);
                            }
                        } elseif ($flag === true) {
                            $out['data-flag'] = true;
                        } elseif (is_string($flag) && $flag !== '') {
                            $out['data-flag'] = $flag;
                        }
                    } elseif ($flag !== '') {
                        $out['data-flag'] = $flag;
                    }
                }
                // Output key order: existing kept keys first (in input order),
                // then newly added class, then newly added style.
                $ordered = [];
                foreach ($attrs as $k => $_) {
                    if ($k === 'data-box') {
                        continue;
                    }
                    if (array_key_exists($k, $out)) {
                        $ordered[$k] = $out[$k];
                    }
                }
                foreach (['class', 'style'] as $k) {
                    if (!array_key_exists($k, $ordered) && array_key_exists($k, $out)) {
                        $ordered[$k] = $out[$k];
                    }
                }
                return $ordered;
            },
            version: '1',
        );
    }
    if ($name === 'mark') {
        return new Plugin(
            on: ['data-mark'],
            with: ['data-box', 'data-seen'],
            run: static function (string $tag, array $attrs): array {
                $out = [];
                foreach ($attrs as $k => $v) {
                    if ($k === 'data-box' || $k === 'data-seen') {
                        $out[$k] = $v;
                    }
                }
                if (array_key_exists('data-mark', $attrs)) {
                    $m = $attrs['data-mark'];
                    if ($m === '-') {
                        unset($out['data-box']);
                    } elseif (is_string($m) && $m !== '') {
                        $out['data-box'] = $m;
                        $out['data-seen'] = $tag;
                    } elseif ($m === true) {
                        $out['data-seen'] = true;
                    }
                }
                return $out;
            },
            version: '1',
        );
    }
    throw new RuntimeException('unknown test plugin: ' . $name);
}

/** Conformance test host filters (SPEC §10.5). */
function testHostFilters(): array
{
    return [
        'url' => static function (string $path): string {
            if ($path === '!error') {
                throw new RuntimeException('url failed');
            }
            if (str_starts_with($path, '/')) {
                return 'https://example.test' . $path;
            }
            if (str_contains($path, ':')) {
                return $path;
            }
            return 'https://example.test/' . $path;
        },
        'asset' => static function (string $path): string {
            if ($path === '!error') {
                throw new RuntimeException('asset failed');
            }
            if (str_starts_with($path, '/')) {
                return '/static' . $path . '?v=1';
            }
            return '/static/' . $path . '?v=1';
        },
        't' => static function (string $text, array $params): string {
            if ($text === '!error') {
                throw new RuntimeException('t failed');
            }
            $out = '';
            $len = strlen($text);
            for ($i = 0; $i < $len;) {
                $next = $i + 1 < $len ? $text[$i + 1] : '';
                if ($text[$i] === ':' && $next !== '' && (($next >= 'A' && $next <= 'Z') || ($next >= 'a' && $next <= 'z') || $next === '_')) {
                    $j = $i + 2;
                    while ($j < $len) {
                        $ch = $text[$j];
                        if (!(($ch >= 'A' && $ch <= 'Z') || ($ch >= 'a' && $ch <= 'z') || ($ch >= '0' && $ch <= '9') || $ch === '_')) {
                            break;
                        }
                        $j++;
                    }
                    $name = substr($text, $i + 1, $j - $i - 1);
                    if (array_key_exists($name, $params)) {
                        $v = $params[$name];
                        if ($v === null) {
                            $out .= '';
                        } elseif (is_bool($v)) {
                            $out .= $v ? 'true' : 'false';
                        } elseif (is_float($v) || is_int($v)) {
                            $out .= Number::toString((float) $v);
                        } else {
                            $out .= (string) $v;
                        }
                        $i = $j;
                        continue;
                    }
                    $out .= substr($text, $i, $j - $i);
                    $i = $j;
                    continue;
                }
                $out .= $text[$i];
                $i++;
            }
            return $out;
        },
    ];
}

// PHP warnings and notices are engine bugs: turn them into exceptions so the
// case fails loudly instead of hiding behind a warning (review E7).
set_error_handler(function (int $severity, string $message, string $file, int $line): bool {
    throw new ErrorException($message, 0, $severity, $file, $line);
});

function snippet(?string $s): string
{
    if ($s === null) {
        return '(null)';
    }
    $s = str_replace(["\r", "\n", "\t"], ['\r', '\n', '\t'], $s);
    return strlen($s) > 160 ? substr($s, 0, 160) . '…' : $s;
}

$root = dirname(__DIR__, 2);
$testsDir = $root . '/tests';
$groupFilter = $argv[1] ?? null;

if (!is_dir($testsDir)) {
    fwrite(STDERR, "no tests directory at $testsDir\n");
    exit(2);
}

$groups = [];
foreach (scandir($testsDir) as $g) {
    if ($g === '.' || $g === '..' || !is_dir("$testsDir/$g")) {
        continue;
    }
    if ($groupFilter !== null && $g !== $groupFilter) {
        continue;
    }
    $groups[] = $g;
}
sort($groups);

$totalPassed = 0;
$totalFailed = 0;
$failures = [];
$caseCount = 0;

foreach ($groups as $group) {
    $passed = 0;
    $failed = 0;
    $cases = [];
    foreach (scandir("$testsDir/$group") as $c) {
        if ($c === '.' || $c === '..' || !is_dir("$testsDir/$group/$c")) {
            continue;
        }
        $cases[] = $c;
    }
    sort($cases);
    foreach ($cases as $case) {
        $caseCount++;
        $dir = "$testsDir/$group/$case";
        $dataJson = file_get_contents("$dir/data.json");
        $meta = json_decode((string) file_get_contents("$dir/meta.json"), true);
        $mode = $meta['mode'] ?? 'strict';
        $hasExpected = is_file("$dir/expected.html");
        $hasError = is_file("$dir/expected-error.txt");

        $got = null;
        $gotError = null;
        $gotStacks = null;
        try {
            $data = Json::decode((string) $dataJson);
            $app = is_file("$dir/app.json")
                ? Json::decode((string) file_get_contents("$dir/app.json"))
                : new \Ztml\ZtmlMap();
            $appKeys = [];
            foreach ($app->entries() as [$k, $v]) {
                $appKeys[] = $k;
            }
            // The case folder is the file root (§5.6): path ui/table is the file
            // ui/table.html here. The engine has already validated the path
            // before calling the loader; the realpath check is defense in depth
            // so a target can never read outside the case folder.
            $loader = static function (string $path) use ($dir): ?string {
                $f = $dir . '/' . $path . '.html';
                if (!is_file($f)) {
                    return null;
                }
                $real = realpath($f);
                $root = realpath($dir);
                if ($real === false || $root === false || !str_starts_with($real, $root . '/')) {
                    return null;
                }
                return (string) file_get_contents($real);
            };
            // The case is compiled as the path "template" (§5.6): the entry
            // comes from the loader like any other file (review M3).
            $plugins = [];
            foreach ($meta['plugins'] ?? [] as $pname) {
                $plugins[] = testPlugin($pname);
            }
            $filterNames = $meta['filters'] ?? [];
            $compiled = Ztml::compileFile('template', $loader, $appKeys, null, $plugins, $filterNames);
            $block = $meta['block'] ?? null;
            $renderFilters = $filterNames !== [] ? testHostFilters() : [];
            $result = Ztml::renderResult($compiled, $data, $mode, $app, $block, $renderFilters);
            $got = $result->output;
            $gotStacks = $result->stacks;
        } catch (ZtmlError $e) {
            $gotError = $e->toConformance() . "\n";
        } catch (\Throwable $e) {
            $gotError = 'ENGINE-CRASH ' . get_class($e) . ': ' . $e->getMessage() . "\n";
        }

        $ok = false;
        $detail = '';
        if ($hasError) {
            $want = (string) file_get_contents("$dir/expected-error.txt");
            if ($gotError !== null) {
                $ok = ($gotError === $want);
                $detail = $ok ? '' : "want error " . trim($want) . ", got " . trim($gotError);
            } else {
                $detail = "want error " . trim($want) . ", got output " . snippet($got);
            }
        } elseif ($hasExpected) {
            $want = (string) file_get_contents("$dir/expected.html");
            if ($gotError !== null) {
                $detail = "want output, got " . trim($gotError);
            } else {
                $ok = ($got === $want);
                $detail = $ok ? '' : "output differs\n  want: " . snippet($want) . "\n  got:  " . snippet($got);
            }
        } else {
            $detail = 'case has neither expected.html nor expected-error.txt';
        }

        // Stacks (§5.7): expected-stacks.json has the left-over stacks by name in
        // order; without it there must be none. On an error there are no stacks.
        $hasStacksFile = is_file("$dir/expected-stacks.json");
        if ($hasStacksFile) {
            $wantStacks = Json::decode((string) file_get_contents("$dir/expected-stacks.json"));
            $wantEntries = $wantStacks instanceof \Ztml\ZtmlMap ? $wantStacks->entries() : null;
            $gotEntries = $gotStacks !== null ? $gotStacks->entries() : null;
            if ($gotEntries !== $wantEntries) {
                $ok = false;
                $detail .= ($detail !== '' ? '; ' : '') . 'stacks differ: want '
                    . json_encode($wantEntries) . ', got ' . json_encode($gotEntries);
            }
        } elseif ($gotStacks !== null && $gotStacks->count() > 0) {
            $ok = false;
            $detail .= ($detail !== '' ? '; ' : '') . 'left-over stacks without expected-stacks.json: '
                . json_encode($gotStacks->entries());
        }

        if ($ok) {
            $passed++;
        } else {
            $failed++;
            $failures[] = "$group/$case: $detail";
        }
    }
    $totalPassed += $passed;
    $totalFailed += $failed;
    printf("%-22s %3d passed, %3d failed\n", $group, $passed, $failed);
}

if ($caseCount === 0) {
    fwrite(STDERR, "no cases found\n");
    exit(2);
}

echo "\n";
if ($failures !== []) {
    echo "Failures:\n";
    foreach ($failures as $f) {
        echo "  - $f\n";
    }
    echo "\n";
}
printf("TOTAL: %d passed, %d failed (%d cases)\n", $totalPassed, $totalFailed, $caseCount);
exit($totalFailed > 0 ? 1 : 0);
